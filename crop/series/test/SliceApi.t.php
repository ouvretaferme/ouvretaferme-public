<?php
namespace series;

/**
 * Test bout-en-bout de l'API publique series\Slice (crop/series/api/Slice_0_1beta.a.php).
 *
 * Contrairement aux autres modules exposés, Slice_0_1betaApi ne déclare aucune route dans son
 * __construct() (pas de list/create/read/update/delete) : c'est un pur sous-élément, utilisé
 * uniquement via la correlation 'varieties' de series\Cultivation (cf CultivationApi.t.php,
 * `$data->exportCollection($e['cSlice'])`). getNewModel()/getNewElement() lèvent explicitement
 * \UnsupportedException. Ce test documente cet état (pas de endpoint HTTP direct à tester) plutôt
 * que d'appeler \dev\ApiTest::callApi() sur une route qui n'existe pas.
 *
 * Une part s'écrit donc dans la répartition `varieties` de cinq routes : la culture d'une série, créée seule ou avec sa
 * série, puis modifiée, et l'espèce d'un itinéraire technique, créée puis modifiée. Une part sans `variety`, ou qui
 * l'écrit `variete`, s'enregistrait en variété inconnue derrière un 2xx, à la place de celle que le client avait choisie
 * (relevé le 2026-12-25). Elle est refusée en nommant sa position, et rien ne s'écrit. Une variété inconnue se demande
 * par `variety` à null, et non par une chaine vide. La répartition est une liste : la forme du formulaire, un objet de
 * listes, est refusée.
 *
 * Un pourcentage garde sa virgule : 33,7 et 66,3 s'enregistraient 33 et 66 derrière un 2xx (relevé le 2026-12-26). Une
 * surface, une longueur et un nombre de plants sont des entiers, une virgule y est refusée.
 *
 * Lancement : dev/test package=series file=SliceApi
 */
class SliceApiTest extends SeriesFixtureTest {

	protected function getTransactionModel(): \ModuleModel {
		return new SliceModel();
	}

	public function testNoDirectRoute(): void {

		$api = new Slice_0_1betaApi();

		// ApiData construit lui-même son Api à partir du routeInfo, il attend donc la description
		// de route et non l'instance. Slice n'en déclarant aucune, on en fabrique une minimale.
		$routeInfo = ['class' => Slice_0_1betaApi::class];

		try {
			$api->getNewModel(new \ApiData($routeInfo, new \api\AccessToken()));
			$this->assertFail('Slice_0_1betaApi::getNewModel() was expected to throw \UnsupportedException');
		} catch(\UnsupportedException) {
			$this->assertTrue(TRUE);
		}

		try {
			$api->getNewElement(new \ApiData($routeInfo, new \api\AccessToken()));
			$this->assertFail('Slice_0_1betaApi::getNewElement() was expected to throw \UnsupportedException');
		} catch(\UnsupportedException) {
			$this->assertTrue(TRUE);
		}

	}

	/**
	 * Vérifie que Slice est bien exposé comme sous-objet de series\Cultivation (seul chemin HTTP
	 * qui le fait apparaître réellement) : couverture fonctionnelle complémentaire dans
	 * series/test/CultivationApi.t.php (assertion sur 'varieties' dans testReadDelete()).
	 */
	public function testExposedOnlyThroughCultivation(): void {

		$this->assertTrue(in_array('series\Slice', \dev\ApiDocLib::getExposedModules()));

	}

	private function getCultivationBody(\plant\Plant $ePlant, mixed $varieties): array {

		return [
			'plant' => $ePlant['id'],
			'varietiesUnit' => Cultivation::PERCENT,
			'varietiesTool' => NULL,
			'varieties' => $varieties,
			'harvestPeriodExpected' => Cultivation::MONTH,
			'harvestMonthsExpected' => NULL,
			'harvestWeeksExpected' => NULL,
		] + $this->getConduct();

	}

	/** La conduite que la culture d'une série et l'espèce d'un itinéraire ont en commun. */
	private function getConduct(): array {

		return [
			'distance' => Cultivation::SPACING,
			'density' => NULL,
			'rows' => NULL,
			'plantSpacing' => NULL,
			'rowSpacing' => NULL,
			'seedling' => NULL,
			'seedlingSeeds' => NULL,
			'yieldExpected' => NULL,
			'mainUnit' => Cultivation::KG,
		];

	}

	/** Les variétés enregistrées pour les cultures `$cCultivation`, avec leur part. */
	private function getSlices(\Collection $cCultivation): array {

		return Slice::model()
			->select('variety', 'partPercent')
			->whereCultivation('IN', $cCultivation)
			->sort(['id' => SORT_ASC])
			->getCollection()
			->makeArray(fn(Slice $eSlice) => [$eSlice['variety']['id'], $eSlice['partPercent']]);

	}

	private function getSlicesCrop(\Collection $cCrop): array {

		return \sequence\Slice::model()
			->select('variety', 'partPercent')
			->whereCrop('IN', $cCrop)
			->sort(['id' => SORT_ASC])
			->getCollection()
			->makeArray(fn(\sequence\Slice $eSlice) => [$eSlice['variety']['id'], $eSlice['partPercent']]);

	}

	private function getCultivationsOf(Series $eSeries): \Collection {

		return Cultivation::model()
			->select('id')
			->whereSeries($eSeries)
			->getCollection();

	}

	/**
	 * Joue chaque part fautive en seconde position, puis chaque valeur qui n'est pas une liste, et enfin la répartition juste.
	 *
	 * @param string $list La répartition, telle que le refus doit la nommer.
	 * @param \Closure $write L'envoi d'une répartition.
	 * @param \Closure $read Ce que la route aurait écrit, avant et après un refus.
	 * @param \Closure $getSlices Les parts enregistrées, d'après la réponse à l'envoi juste.
	 */
	private function assertEachSlice(string $list, \plant\Plant $ePlant, \Closure $write, \Closure $read, \Closure $getSlices): void {

		$variety = $this->createVariety($ePlant)['id'];
		$varietyOther = $this->createVariety($ePlant)['id'];

		$first = ['variety' => $variety, 'partPercent' => 60];
		$before = $read();

		foreach([
			'sans variety' => [['partPercent' => 40], 'Crop::varieties.variety', '.variety'],
			'variety vide' => [['variety' => '', 'partPercent' => 40], 'Crop::varieties.variety', '.variety'],
			'variety mal écrit' => [['variete' => $varietyOther, 'partPercent' => 40], 'property_unknown', '.variete'],
			'une clé de trop' => [['variety' => $varietyOther, 'partPercent' => 40, 'part' => 40], 'property_unknown', '.part'],
			'une colonne que la lecture ne rend pas' => [['variety' => $varietyOther, 'partPercent' => 40, 'plant' => $ePlant['id']], 'property_unknown', '.plant'],
			'une liste' => [[$varietyOther, 40], 'property_unknown', '.0'],
			'la seule référence de la variété' => [$varietyOther, 'Crop::varieties.object', ''],
			'un texte' => ['x', 'Crop::varieties.object', ''],
			'null' => [NULL, 'Crop::varieties.object', ''],
		] as $label => [$slice, $code, $key]) {

			$response = $write([$first, $slice]);
			$message = $response['body'][0]['message'] ?? '';

			$this->assertEquals([400, [$code]], [$response['status'], array_column($response['body'], 'code')], $label.' : '.json_encode($response['body']));
			$this->assertTrue(str_contains(' '.$message.' ', ' '.$list.'[1]'.$key.' '), $label.', le message nomme la part : « '.$message.' »');
			$this->assertEquals($before, $read(), $label.', rien n\'est écrit');

		}

		foreach([
			'la forme du formulaire' => ['variety' => [(string)$variety], 'varietyCreate' => [''], 'varietyPartPercent' => ['100']],
			'une ligne vide du formulaire' => ['variety' => [''], 'varietyCreate' => [''], 'varietyPartPercent' => ['100']],
			'une part sans sa liste' => $first,
			'un texte' => 'x',
			'null' => NULL,
		] as $label => $varieties) {

			$response = $write($varieties);

			$this->assertEquals([400, ['Crop::varieties.list']], [$response['status'], array_column($response['body'], 'code')], $label.' : '.json_encode($response['body']));
			$this->assertEquals($list.' n\'est pas une liste. Envoyez les variétés en liste, un objet par variété.', $response['body'][0]['message'] ?? NULL, $label);
			$this->assertEquals($before, $read(), $label.', rien n\'est écrit');

		}

		$response = $write([$first, ['variety' => NULL, 'partPercent' => 40]]);

		$this->assertTrue(in_array($response['status'], [200, 201], TRUE), json_encode($response['body']));
		$this->assertEquals([[$variety, 60.0], [\plant\PlantSetting::VARIETY_UNKNOWN, 40.0]], $getSlices($response['body']), 'la variété choisie, et la variété inconnue pour null');

	}

	public function testCultivationIsCreated(): void {

		$eSeries = $this->createSeries();
		$ePlant = $this->createPlant();

		$this->assertEachSlice(
			'varieties',
			$ePlant,
			fn(mixed $varieties): array => $this->callApi('POST', 'seriesCultivation', body: ['series' => $eSeries['id']] + $this->getCultivationBody($ePlant, $varieties)),
			fn(): int => $this->getCultivationsOf($eSeries)->count(),
			fn(array $body): array => $this->getSlices(new \Collection([new Cultivation(['id' => $body['id']])]))
		);

	}

	public function testCultivationIsUpdated(): void {

		$ePlant = $this->createPlant();
		$eCultivation = $this->createCultivation($this->createSeries(), $ePlant);
		$this->createSlice($eCultivation, $this->createVariety($ePlant));

		$cCultivation = new \Collection([$eCultivation]);

		$this->assertEquals(1, count($this->getSlices($cCultivation)), 'la culture a une variété');

		$this->assertEachSlice(
			'varieties',
			$ePlant,
			fn(mixed $varieties): array => $this->callApi('PUT', 'seriesCultivation/{id}', body: [
				'properties' => ['plant', 'varietiesUnit', 'varietiesTool', 'varieties'],
				'plant' => $ePlant['id'],
				'varietiesUnit' => Cultivation::PERCENT,
				'varietiesTool' => NULL,
				'varieties' => $varieties
			], get: ['id' => $eCultivation['id']]),
			fn(): array => $this->getSlices($cCultivation),
			fn(): array => $this->getSlices($cCultivation)
		);

	}

	/** La répartition fautive est celle de la seconde culture : le refus nomme les deux positions. */
	public function testSeriesIsCreated(): void {

		$ePlant = $this->createPlant();
		$ePlantFirst = $this->createPlant();

		$this->assertEachSlice(
			'cultivations[1].varieties',
			$ePlant,
			fn(mixed $varieties): array => $this->callApi('POST', 'series', body: [
				'sequence' => NULL,
				'name' => 'Série d\'une répartition',
				'cycle' => Series::ANNUAL,
				'use' => Series::BLOCK,
				'mode' => Series::OPEN_FIELD,
				'season' => $this->getSeason(),
				'areaTarget' => 100,
				'lengthTarget' => NULL,
				'bedWidth' => NULL,
				'alleyWidth' => NULL,
				'cultivations' => [$this->getCultivationBody($ePlantFirst, []), $this->getCultivationBody($ePlant, $varieties)]
			]),
			fn(): array => [Series::model()->count(), Cultivation::model()->count()],
			fn(array $body): array => $this->getSlices($this->getCultivationsOf(new Series(['id' => $body['id']])))
		);

	}

	public function testCropIsCreated(): void {

		$eSequence = $this->createSequence(1);
		$ePlant = $this->createPlant();

		$this->assertEachSlice(
			'varieties',
			$ePlant,
			fn(mixed $varieties): array => $this->callApi('POST', 'sequenceCrop', body: [
				'sequence' => $eSequence['id'],
				'plant' => $ePlant['id'],
				'varieties' => $varieties,
				'actions' => []
			] + $this->getConduct()),
			fn(): int => $this->getCrops($eSequence)->count(),
			fn(array $body): array => $this->getSlicesCrop(new \Collection([new \sequence\Crop(['id' => $body['id']])]))
		);

	}

	public function testCropIsUpdated(): void {

		$cCrop = $this->getCrops($this->createSequence(1));
		$eCrop = $cCrop->first();
		$this->createSliceCrop($eCrop, $this->createVariety($eCrop['plant']));

		$this->assertEquals(1, count($this->getSlicesCrop($cCrop)), 'l\'espèce a une variété');

		$put = fn(mixed $varieties): array => $this->callApi('PUT', 'sequenceCrop/{id}', body: [
			'properties' => ['plant', 'varieties'],
			'plant' => $eCrop['plant']['id'],
			'varieties' => $varieties
		], get: ['id' => $eCrop['id']]);

		$this->assertEachSlice(
			'varieties',
			$eCrop['plant'],
			$put,
			fn(): array => $this->getSlicesCrop($cCrop),
			fn(): array => $this->getSlicesCrop($cCrop)
		);

		$response = $put([['variety' => NULL, 'partPercent' => 100, 'partArea' => NULL]]);

		$this->assertEquals([400, 'property_unknown'], [$response['status'], $response['body'][0]['code'] ?? NULL], 'une espèce d\'itinéraire se répartit en pourcentage seulement');

	}

	/** Les parts de la culture `$cultivation`, dans l'ordre où elles ont été envoyées. */
	private function getParts(int $cultivation, string $part): array {

		return Slice::model()
			->select($part)
			->whereCultivation($cultivation)
			->sort(['id' => SORT_ASC])
			->getCollection()
			->makeArray(fn(Slice $eSlice) => $eSlice[$part]);

	}

	/** Un pourcentage s'enregistre et se relit avec sa virgule, sur une série comme sur un itinéraire, même si le total ne fait pas 100. */
	public function testPercentKeepsItsDecimals(): void {

		$ePlant = $this->createPlant();
		$varieties = [$this->createVariety($ePlant)['id'], $this->createVariety($ePlant)['id'], NULL];
		$cultivation = $this->createCultivation($this->createSeries(), $ePlant)['id'];

		$cCrop = $this->getCrops($this->createSequence(1));
		$eCrop = $cCrop->first();
		$varietiesCrop = [$this->createVariety($eCrop['plant'])['id'], $this->createVariety($eCrop['plant'])['id'], NULL];

		$getSlices = fn(array $varieties, array $parts): array => array_map(fn(?int $variety, float|int $part) => ['variety' => $variety, 'partPercent' => $part], array_slice($varieties, 0, count($parts)), $parts);

		// La lecture range les parts par nom de variété, celui du décor au hasard
		$getRead = function(array $response): array {

			$parts = array_column($response['body']['varieties'] ?? [], 'partPercent');
			sort($parts);

			return [$response['status'], $parts];

		};

		foreach([[33.7, 66.3], [33.3, 33.3, 33.3], [33.33, 33.33, 33.33], [0.5, 99.5], [40, 60]] as $parts) {

			$label = implode(' + ', $parts);
			$expected = array_map(floatval(...), $parts);

			$response = $this->callApi('PUT', 'seriesCultivation/{id}', body: [
				'properties' => ['plant', 'varietiesUnit', 'varietiesTool', 'varieties'],
				'plant' => $ePlant['id'],
				'varietiesUnit' => Cultivation::PERCENT,
				'varietiesTool' => NULL,
				'varieties' => $getSlices($varieties, $parts)
			], get: ['id' => $cultivation]);

			$this->assertEquals([200, $expected], $getRead($response), 'la série rend '.$label.' : '.json_encode($response['body']));
			$this->assertEquals($expected, $this->getParts($cultivation, 'partPercent'), 'la série enregistre '.$label);

			$response = $this->callApi('PUT', 'sequenceCrop/{id}', body: [
				'properties' => ['plant', 'varieties'],
				'plant' => $eCrop['plant']['id'],
				'varieties' => $getSlices($varietiesCrop, $parts)
			], get: ['id' => $eCrop['id']]);

			$this->assertEquals([200, $expected], $getRead($response), 'l\'itinéraire rend '.$label.' : '.json_encode($response['body']));
			$this->assertEquals($expected, array_column($this->getSlicesCrop($cCrop), 1), 'l\'itinéraire enregistre '.$label);

		}

	}

	/** Le formulaire poste un texte, avec un point ou une virgule. Un nombre de plateaux garde aussi la sienne. */
	public function testFormKeepsDecimals(): void {

		$eTool = new \work\Tool(['id' => 1]);

		foreach([
			['varietyPartPercent', ['33.7', '66,3'], Cultivation::PERCENT, 'partPercent', [33.7, 66.3]],
			['varietyPartTray', [$eTool['id'] => ['1.5', '2,5']], Cultivation::TRAY, 'partTray', [1.5, 2.5]],
			['varietyPartArea', ['12', '1 200'], Cultivation::AREA, 'partArea', [12.0, 1200.0]],
		] as [$field, $posted, $unit, $part, $expected]) {

			$cSlice = \sequence\SliceLib::prepare(
				new Cultivation(['plant' => $this->getPlant(), 'structure' => $this->eStructure, 'varietiesUnit' => $unit, 'varietiesTool' => ($unit === Cultivation::TRAY) ? $eTool : new \work\Tool()]),
				['variety' => [(string)$this->getVariety()['id'], ''], 'varietyCreate' => ['', ''], $field => $posted],
				'varieties'
			);

			$this->assertEquals($expected, $cSlice->getColumn($part), $field);

		}

	}

	/** Une surface, une longueur ou un nombre de plants à virgule est refusé, et rien ne s'écrit : il s'arrondissait en dessous. */
	public function testWholePartsRefuseDecimals(): void {

		$ePlant = $this->createPlant();
		$variety = $this->createVariety($ePlant)['id'];
		$eCultivation = $this->createCultivation($this->createSeries(), $ePlant);
		$this->createSlice($eCultivation, new \plant\Variety(['id' => $variety]));

		foreach([Cultivation::AREA => 'partArea', Cultivation::LENGTH => 'partLength', Cultivation::PLANT => 'partPlant'] as $unit => $part) {

			$write = fn(array $varieties): array => $this->callApi('PUT', 'seriesCultivation/{id}', body: [
				'properties' => ['plant', 'varietiesUnit', 'varietiesTool', 'varieties'],
				'varietiesUnit' => $unit
			] + $this->getCultivationBody($ePlant, $varieties), get: ['id' => $eCultivation['id']]);

			$before = $this->getSlices(new \Collection([$eCultivation]));

			$response = $write([['variety' => $variety, $part => 60], ['variety' => NULL, $part => 39.5]]);

			$this->assertEquals([400, ['Crop::variety.partInteger']], [$response['status'], array_column($response['body'], 'code')], $part.' : '.json_encode($response['body']));
			$this->assertEquals('Au m², au mL, au plant ou à la graine, répartissez les variétés en nombres entiers. Seuls un pourcentage et un nombre de plateaux peuvent avoir une virgule.', $response['body'][0]['message'] ?? NULL, $part);
			$this->assertEquals($before, $this->getSlices(new \Collection([$eCultivation])), $part.', rien n\'est écrit');

			$response = $write([['variety' => $variety, $part => 60.0], ['variety' => NULL, $part => 39]]);

			$this->assertEquals(200, $response['status'], $part.' : '.json_encode($response['body']));
			$this->assertEquals([60, 39], $this->getParts($eCultivation['id'], $part), $part.', un entier écrit 60.0 passe');

		}

	}

	/** Une part se lit avec la virgule française, et trois parts qui font 100 à l'écriture font 100 à l'écran. */
	public function testDecimalsAreShown(): void {

		$this->assertEquals('33,7 %', new Slice(['partPercent' => 33.7])->formatPart(new Cultivation()));
		$this->assertEquals('33,7 %', new \sequence\Slice(['partPercent' => 33.7])->formatPart(new \sequence\Crop()));
		$this->assertEquals('40 %', new Slice(['partPercent' => 40.0])->formatPart(new Cultivation()), 'un pourcentage entier n\'a pas de virgule');

		$ui = new class() extends CultivationUi {
			public function getInfo(Cultivation $eCultivation): array {
				return $this->getVarietiesInfo($eCultivation, new \Collection());
			}
		};

		foreach([
			'33.4 + 33.3 + 33.3' => [[33.4, 33.3, 33.3], '100', 'color-success', []],
			'33.3 trois fois' => [[33.3, 33.3, 33.3], '99,9', 'color-todo', ['Les variétés couvrent 99,9 % de l\'assolement.']],
			'33.33 trois fois' => [[33.33, 33.33, 33.33], '99,99', 'color-todo', ['Les variétés couvrent 99,99 % de l\'assolement.']],
			'60 + 40' => [[60.0, 40.0], '100', 'color-success', []],
		] as $label => [$parts, $sum, $color, $infos]) {

			$cSlice = new \Collection(array_map(fn(float $part) => new \sequence\Slice(['variety' => new \plant\Variety(), 'partPercent' => $part]), $parts));

			$this->assertEquals($infos, $ui->getInfo(new Cultivation(['varietiesUnit' => Cultivation::PERCENT, 'cSlice' => $cSlice])), $label.', la fiche de la série');

			$h = new \sequence\SliceUi()->choose(new \util\FormUi(), '[0]', new \sequence\Crop(['structure' => $this->eStructure]), $cSlice);

			$this->assertEquals(1, preg_match('/class="slice-item-limit[^"]*\b(color-[a-z]+)" data-unit="percent"><span class="slice-item-sum">([^<]*)</', $h, $matches), $label.', le formulaire a son total');
			$this->assertEquals([$color, $sum], [$matches[1] ?? NULL, $matches[2] ?? NULL], $label.', le total du formulaire');
			$this->assertEquals(count($parts) + 1, preg_match_all('/<input(?=[^>]*varietyPartPercent)[^>]*step="any"/', $h), $label.', chaque part se saisit avec une virgule');

		}

	}

	/** Une répartition relue se renvoie telle quelle, à la culture d'une série sous chaque unité, et à l'espèce d'un itinéraire. */
	public function testReadSlicesAreAccepted(): void {

		$ePlant = $this->createPlant();
		$variety = $this->createVariety($ePlant)['id'];

		$getParts = fn(array $body): array => array_map(fn(array $slice) => array_diff_key($slice, ['id' => TRUE]), $body['varieties'] ?? []);

		$cultivation = $this->createCultivation($this->createSeries(), $ePlant)['id'];

		foreach([Cultivation::PERCENT => 'partPercent', Cultivation::AREA => 'partArea', Cultivation::LENGTH => 'partLength', Cultivation::PLANT => 'partPlant'] as $unit => $part) {

			$write = $this->callApi('PUT', 'seriesCultivation/{id}', body: [
				'properties' => ['plant', 'varietiesUnit', 'varietiesTool', 'varieties'],
				'plant' => $ePlant['id'],
				'varietiesUnit' => $unit,
				'varietiesTool' => NULL,
				'varieties' => [['variety' => $variety, $part => 60], ['variety' => NULL, $part => 40]]
			], get: ['id' => $cultivation]);

			$this->assertEquals(200, $write['status'], $unit.' : '.json_encode($write['body']));

			$read = $this->callApi('GET', 'seriesCultivation/{id}', get: ['id' => $cultivation])['body'];
			$this->assertEquals([60.0, 40.0], array_map(floatval(...), array_column($read['varieties'], $part)), $unit);

			$again = $this->callApi('PUT', 'seriesCultivation/{id}', body: $read, get: ['id' => $cultivation]);

			$this->assertEquals([200, $getParts($read)], [$again['status'], $getParts($again['body'])], $unit.' : '.json_encode($again['body']));

		}

		$crop = $this->callApi('POST', 'sequenceCrop', body: [
			'sequence' => $this->createSequence(1)['id'],
			'plant' => $ePlant['id'],
			'varieties' => [['variety' => $variety, 'partPercent' => 60], ['variety' => NULL, 'partPercent' => 40]],
			'actions' => []
		] + $this->getConduct())['body'];

		$read = $this->callApi('GET', 'sequenceCrop/{id}', get: ['id' => $crop['id']])['body'];
		$this->assertEquals([60.0, 40.0], array_column($read['varieties'], 'partPercent'));

		$again = $this->callApi('PUT', 'sequenceCrop/{id}', body: $read + ['actions' => []], get: ['id' => $crop['id']]);

		$this->assertEquals([200, $getParts($read)], [$again['status'], $getParts($again['body'])], json_encode($again['body']));

	}

}
?>
