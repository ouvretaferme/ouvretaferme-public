<?php
namespace sequence;

require_once __DIR__.'/../../../base/structure/test/StructureConnectionFixture.php';

/**
 * Test bout-en-bout des trois ressources de l'itinéraire technique : sequence\Sequence,
 * sequence\Crop et sequence\Flow (crop/sequence/api/).
 *
 * Le cas central est la création d'un itinéraire, qui n'est pas un create ordinaire : les espèces
 * s'envoient avec lui sous `plantsList`, et SequenceLib::create() en fait autant de cultures.
 *
 * L'itinéraire, ses espèces et ses interventions se posent par le décor de `series`
 * (`\series\SeriesFixtureTest`), dans la transaction de la méthode. Le témoin d'une autre
 * structure est un numéro que la base de la structure ne porte pas, sauf pour l'espèce d'une culture,
 * posée dans la base connectée sous la seconde structure du décor.
 *
 * Lancement : dev/test package=sequence file=SequenceApi
 */
class SequenceApiTest extends \series\SeriesFixtureTest {

	use \structure\StructureConnectionFixture;

	protected function getTransactionModel(): \ModuleModel {
		return new SequenceModel();
	}

	/**
	 * Un itinéraire du décor qui porte deux espèces, et sur chacune une intervention et une part
	 * variétale : la liste des cultures ne vérifie l'identifiant des parts que s'il y en a. Il est relu
	 * par la sélection que la ressource expose, le compteur `plants` étant celui que
	 * `SequenceLib::create()` a posé.
	 */
	private function getSequenceComplete(): Sequence {

		return $this->once('sequenceComplete', function() {

			$eSequence = $this->createSequence();

			foreach($this->getCrops($eSequence) as $eCrop) {
				$this->createFlow($eSequence, $eCrop);
				$this->createSliceCrop($eCrop, $this->createVariety($eCrop['plant']));
			}

			return Sequence::model()
				->select(Sequence::getSelection())
				->whereId($eSequence['id'])
				->get();

		});

	}

	/** Un itinéraire d'une autre structure vit dans la base de celle-ci : son numéro est absent de la base connectée. */
	private function getSequenceOther(): Sequence {

		return new Sequence(['id' => Sequence::model()
			->select(['id' => new \Sql('MAX(id)', 'int')])
			->get()['id'] + 1000]);

	}

	private function getPlants(int $count): \Collection {

		return \plant\Plant::model()
			->select(['id'])
			->whereStructure($this->eStructure)
			->sort(['id' => SORT_DESC])
			->getCollection(0, $count);

	}

	public function testList(): void {

		$this->getSequenceComplete();

		$response = $this->callApi('GET', 'sequenceList', get: ['start' => 1, 'limit' => 20]);

		$this->assertEquals(200, $response['status']);
		$this->assertTrue($response['body']['count'] > 0, 'la structure de référence a des itinéraires');

	}

	public function testRead(): void {

		$eSequence = $this->getSequenceComplete();

		$response = $this->callApi('GET', 'sequence/{id}', get: ['id' => $eSequence['id']]);

		$this->assertEquals(200, $response['status']);
		$this->assertEquals($eSequence['name'], $response['body']['name'] ?? NULL);
		$this->assertEquals($eSequence['plants'], $response['body']['plants'] ?? NULL);
		$this->assertFalse(array_key_exists('createdAt', $response['body']));
		$this->assertFalse(array_key_exists('author', $response['body']));

	}

	/** Un itinéraire d'une autre structure ne se lit pas. */
	public function testReadIsScopedToStructure(): void {

		$eSequenceOther = $this->getSequenceOther();

		$response = $this->callApi('GET', 'sequence/{id}', get: ['id' => $eSequenceOther['id']]);

		$this->assertEquals(404, $response['status']);
		$this->assertEquals('not_found', $response['body'][0]['code'] ?? NULL);

	}

	/** Les espèces envoyées avec l'itinéraire deviennent ses cultures, et le compteur les compte. */
	public function testCreate(): void {

		$cPlant = $this->getPlants(2);

		$this->assertEquals(2, $cPlant->count(), 'la structure a au moins deux espèces');

		$create = $this->callApi('POST', 'sequence', body: [
			'name' => 'Itinéraire de test API '.uniqid(),
			'cycle' => Sequence::ANNUAL,
			'perennialLifetime' => NULL,
			'description' => NULL,
			'use' => Sequence::BED,
			'bedWidth' => 80,
			'alleyWidth' => 40,
			'plantsList' => $cPlant->getIds()
		]);

		$this->assertEquals(201, $create['status']);
		$this->assertEquals(2, $create['body']['plants'] ?? NULL, 'le compteur suit les espèces envoyées');

		$id = $create['body']['id'];

		$crops = $this->callApi('GET', 'sequence/{id}/cropsList', get: ['id' => $id]);

		$this->assertEquals(200, $crops['status']);
		$this->assertEquals(2, $crops['body']['count'], 'une culture par espèce');

		// Les cultures sortent triées par nom d'espèce (CropLib::sortByPlant()), pas dans l'ordre envoyé
		$plants = array_column($crops['body']['list'], 'plant');
		sort($plants);

		$expected = $cPlant->getIds();
		sort($expected);

		$this->assertEquals($expected, $plants, 'les cultures portent les espèces envoyées');

	}

	/**
	 * Une espèce d'une autre structure ne fonde pas un itinéraire. Le contrôle est ici et non dans
	 * `plantsList.check`, dont le canRead() ne peut rien dire sans membre connecté.
	 */
	public function testCreateRejectsForeignPlant(): void {

		// Une espèce d'une autre structure vit dans la base de celle-ci : son numéro est absent de la base connectée
		$ePlantOther = new \plant\Plant(['id' => \plant\Plant::model()
			->select(['id' => new \Sql('MAX(id)', 'int')])
			->get()['id'] + 1000]);

		$response = $this->callApi('POST', 'sequence', body: [
			'name' => 'Itinéraire à espèce étrangère',
			'cycle' => Sequence::ANNUAL,
			'perennialLifetime' => NULL,
			'description' => NULL,
			'use' => Sequence::BED,
			'bedWidth' => 80,
			'alleyWidth' => 40,
			'plantsList' => [$ePlantOther['id']]
		]);

		$this->assertEquals(404, $response['status']);
		$this->assertEquals('unknown_plant', $response['body'][0]['code'] ?? NULL);

	}

	/** Un itinéraire sans espèce n'a rien à dérouler : la construction le refuse. */
	public function testCreateRejectsWithoutPlants(): void {

		$response = $this->callApi('POST', 'sequence', body: [
			'name' => 'Itinéraire sans espèce',
			'cycle' => Sequence::ANNUAL,
			'perennialLifetime' => NULL,
			'description' => NULL,
			'use' => Sequence::BED,
			'bedWidth' => 80,
			'alleyWidth' => 40,
			'plantsList' => []
		]);

		$this->assertEquals(400, $response['status']);
		$this->assertEquals('resource_error', $response['body'][0]['type'] ?? NULL);

	}

	public function testUpdate(): void {

		$eSequence = $this->getSequenceComplete();

		$name = 'Itinéraire modifié '.uniqid();

		$response = $this->callApi('PUT', 'sequence/{id}', body: [
			'properties' => ['name'],
			'name' => $name
		], get: ['id' => $eSequence['id']]);

		$this->assertEquals(200, $response['status']);
		$this->assertEquals($name, $response['body']['name'] ?? NULL);

	}

	/**
	 * Une largeur postée sur un itinéraire en surface libre ne s'écrit pas : elle est refusée. La largeur enregistrée
	 * passe, quand un corps relu ne change que l'utilisation du sol.
	 */
	public function testWidthIsRefusedOnBlock(): void {

		$body = [
			'name' => 'Itinéraire en surface libre '.uniqid(),
			'cycle' => Sequence::ANNUAL,
			'perennialLifetime' => NULL,
			'description' => NULL,
			'use' => Sequence::BLOCK,
			'bedWidth' => NULL,
			'alleyWidth' => NULL,
			'plantsList' => [$this->createPlant()['id']]
		];

		$block = $this->callApi('POST', 'sequence', body: $body);
		$bed = $this->callApi('POST', 'sequence', body: ['use' => Sequence::BED, 'bedWidth' => 80, 'alleyWidth' => 40] + $body);

		$this->assertEquals([201, 201], [$block['status'], $bed['status']], json_encode([$block['body'], $bed['body']]));

		foreach(['bedWidth', 'alleyWidth'] as $property) {

			$post = $this->callApi('POST', 'sequence', body: [$property => 80] + $body);

			$this->assertEquals(400, $post['status'], $property.' en création : '.json_encode($post['body']));
			$this->assertEquals('Sequence::'.$property.'.unavailable', $post['body'][0]['code'] ?? NULL);

			$put = $this->callApi('PUT', 'sequence/{id}', body: ['properties' => [$property], $property => 80], get: ['id' => $block['body']['id']]);

			$this->assertEquals(400, $put['status'], $property.' : '.json_encode($put['body']));
			$this->assertEquals('Sequence::'.$property.'.unavailable', $put['body'][0]['code'] ?? NULL);
			$this->assertTrue(str_contains($put['body'][0]['message'] ?? '', 'surface libre'), 'le refus a son message');

		}

		$unknown = $this->callApi('POST', 'sequence', body: ['use' => 'inconnue', 'bedWidth' => 80, 'alleyWidth' => 40] + $body);
		$this->assertEquals(['Sequence::use.check'], array_column($unknown['body'], 'code'), 'une utilisation du sol inconnue est refusée seule');

		$use = $this->callApi('PUT', 'sequence/{id}', body: [
			'properties' => ['use', 'bedWidth', 'alleyWidth'],
			'use' => Sequence::BLOCK,
			'bedWidth' => 80,
			'alleyWidth' => 40
		], get: ['id' => $bed['body']['id']]);

		$this->assertEquals(200, $use['status'], json_encode($use['body']));
		$this->assertEquals([Sequence::BLOCK, NULL, NULL], [$use['body']['use'], $use['body']['bedWidth'], $use['body']['alleyWidth']]);

	}

	/** Le formulaire poste les largeurs qu'il cache en surface libre : elles s'effacent sans refus. */
	public function testFormClearsWidthOnBlock(): void {

		$eSequence = SequenceLib::getById($this->createSequence(1, 'Itinéraire du formulaire '.uniqid())['id']);

		$fw = new \FailWatch();
		$eSequence->build(['use', 'bedWidth', 'alleyWidth'], ['use' => Sequence::BLOCK, 'bedWidth' => 90, 'alleyWidth' => 50], new \PropertyList('update', 'page'));

		$this->assertTrue($fw->ok());
		$this->assertEquals([NULL, NULL], [$eSequence['bedWidth'], $eSequence['alleyWidth']]);

	}

	/** Les cultures d'un itinéraire, avec la répartition de leurs variétés. */
	public function testCropsList(): void {

		$eSequence = $this->getSequenceComplete();

		$response = $this->callApi('GET', 'sequence/{id}/cropsList', get: ['id' => $eSequence['id']]);

		$this->assertEquals(200, $response['status']);
		$this->assertTrue($response['body']['count'] > 0);

		$crop = $response['body']['list'][0];

		$this->assertEquals($eSequence['id'], $crop['sequence']);
		$this->assertTrue(array_key_exists('varieties', $crop), 'la répartition des variétés accompagne la culture');

		// Sans identifiant dans la sous-sélection, une collection fille rend NULL et une notice
		foreach($crop['varieties'] as $slice) {
			$this->assertTrue(($slice['id'] ?? NULL) > 0, 'chaque part porte son identifiant');
		}

	}

	/** Une culture naît dans un itinéraire désigné, et pas dans celui d'une autre structure. */
	public function testCropCreateRejectsForeignSequence(): void {

		$eSequenceOther = $this->getSequenceOther();

		$response = $this->callApi('POST', 'sequenceCrop', body: [
			'sequence' => $eSequenceOther['id'],
			'plant' => $this->getPlants(1)->first()['id'],
			'distance' => Crop::SPACING,
			'density' => NULL,
			'rows' => NULL,
			'plantSpacing' => NULL,
			'rowSpacing' => NULL,
			'seedling' => NULL,
			'seedlingSeeds' => NULL,
			'yieldExpected' => NULL,
			'mainUnit' => Crop::KG,
			'varieties' => [],
			'actions' => []
		]);

		$this->assertEquals(404, $response['status']);
		$this->assertEquals('unknown_sequence', $response['body'][0]['code'] ?? NULL);

	}

	private function getCropBody(Sequence $eSequence, \plant\Plant $ePlant): array {

		return [
			'sequence' => $eSequence['id'],
			'plant' => $ePlant['id'],
			'distance' => Crop::SPACING,
			'density' => NULL,
			'rows' => NULL,
			'plantSpacing' => NULL,
			'rowSpacing' => NULL,
			'seedling' => NULL,
			'seedlingSeeds' => NULL,
			'yieldExpected' => NULL,
			'mainUnit' => Crop::KG,
			'varieties' => [],
			'actions' => []
		];

	}

	/**
	 * Une conduite ou une implantation refusée ne fait plus lever les étapes qui la lisent. Relevé par le
	 * tour des routes d'écriture (dev\ApiWriteTourTest) : chacune répondait 500, « Property … is not set ».
	 */
	public function testCropCreateRejectsWrongTypes(): void {

		$eSequence = $this->createSequence(1);
		$ePlant = $this->createPlant();

		foreach(['distance', 'seedling'] as $property) {

			$response = $this->callApi('POST', 'sequenceCrop', body: [$property => ['x']] + $this->getCropBody($eSequence, $ePlant));

			$this->assertEquals(400, $response['status'], $property.' '.json_encode($response['body']));
			$this->assertTrue(in_array('Crop::'.$property.'.check', array_column($response['body'], 'code')), $property.' '.json_encode($response['body']));

		}

	}

	/**
	 * L'espèce d'une culture se borne par la structure de l'itinéraire, et non par les adhésions du
	 * compte sous lequel l'API écrit : une espèce de la structure entre dans son itinéraire.
	 */
	public function testCropCreateAcceptsOwnPlant(): void {

		$eSequence = $this->createSequence(1);
		$ePlant = $this->createPlant();

		$response = $this->callApi('POST', 'sequenceCrop', body: $this->getCropBody($eSequence, $ePlant));

		$this->assertEquals(201, $response['status'], json_encode($response['body']));
		$this->assertEquals($ePlant['id'], $response['body']['plant'] ?? NULL);
		$this->assertEquals($eSequence['id'], $response['body']['sequence'] ?? NULL);

	}

	/**
	 * 2026 a une semaine 53, qu'un itinéraire ne connait pas : l'étape envoyée se pose en semaine 52.
	 */
	public function testCropCreateReadsWeek53(): void {

		$eSequence = $this->createSequence(1);

		$body = $this->getCropBody($eSequence, $this->createPlant());
		$body['seedling'] = Crop::SOWING;
		$body['seedlingSeeds'] = 1;
		$body['actions'] = [ACTION_SEMIS_DIRECT => ['week' => '2026-W53', 'year' => -1]];

		$response = $this->callApi('POST', 'sequenceCrop', body: $body);

		$this->assertEquals(201, $response['status'], json_encode($response['body']));

		$eFlow = Flow::model()
			->select(['weekOnly', 'yearOnly'])
			->whereCrop($response['body']['id'] ?? NULL)
			->get();

		$this->assertEquals(['weekOnly' => 52, 'yearOnly' => -1], $eFlow->extracts(['weekOnly', 'yearOnly']));

	}

	/**
	 * Une espèce qui porte une autre structure est refusée, y compris quand le compte sous lequel l'API
	 * écrit est membre de cette structure : le temps de l'appel, ce compte est une personne de la seconde
	 * structure du décor.
	 */
	public function testCropCreateRejectsForeignPlant(): void {

		$eStructureForeign = new \structure\Structure(['id' => \structure\FixtureLib::F2]);

		$eMember = \structure\Member::model()
			->select(['user'])
			->whereStructure($eStructureForeign)
			->whereStructureStatus(\structure\Member::ACTIVE)
			->whereStatus(\structure\Member::IN)
			->sort(['id' => SORT_ASC])
			->get();

		if($this->assertDecorPresent($eMember->notEmpty(), 'la seconde structure du décor porte un membre actif') === FALSE) {
			return;
		}

		$eSequence = $this->createSequence(1);

		$ePlant = new \plant\Plant([
			'name' => 'Espèce témoin '.uniqid(),
			'structure' => $eStructureForeign,
			'cycle' => \plant\Plant::ANNUAL,
		]);

		// Écrite sans `PlantLib::create()` ni `build()` : le produit ne range jamais l'espèce d'une structure dans la
		// base d'une autre, et c'est cet état que l'étape doit refuser. `createPlantForeign()` du décor ne convient pas :
		// sa structure témoin est quelconque, quand le cas demande une structure dont le compte de l'appel est membre
		\plant\Plant::model()->insert($ePlant);

		$apiUserId = \user\UserSetting::$apiUserId;
		$eUserOnline = \user\ConnectionLib::getOnline();

		\user\UserSetting::$apiUserId = $eMember['user']['id'];
		\structure\MemberLib::clearCache();

		try {
			$response = $this->callApi('POST', 'sequenceCrop', body: $this->getCropBody($eSequence, $ePlant));
			$isMember = \structure\StructureLib::getById($eStructureForeign['id'])->canWrite();
		} finally {
			\user\UserSetting::$apiUserId = $apiUserId;
			\structure\MemberLib::clearCache();
			\user\ConnectionLib::setOnline($eUserOnline);
		}

		$this->assertTrue($isMember, 'le compte de l\'appel est membre de la structure de l\'espèce');
		$this->assertEquals(400, $response['status'], json_encode($response['body']));
		$this->assertEquals('Crop::plant.check', $response['body'][0]['code'] ?? NULL);

	}

	/** Les interventions d'un itinéraire, avec leur fenêtre en semaines relatives. */
	public function testFlowsList(): void {

		$eSequence = $this->getSequenceComplete();

		$response = $this->callApi('GET', 'sequence/{id}/flowsList', get: ['id' => $eSequence['id']]);

		$this->assertEquals(200, $response['status']);
		$this->assertTrue($response['body']['count'] > 0, 'l\'itinéraire porte des interventions');

		$flow = $response['body']['list'][0];

		$this->assertEquals($eSequence['id'], $flow['sequence']);
		$this->assertTrue(array_key_exists('action', $flow));
		$this->assertTrue(array_key_exists('weekOnly', $flow) and array_key_exists('weekStart', $flow));

	}

	/** Une intervention rattachée à une culture d'un autre itinéraire est refusée. */
	public function testFlowCreateRejectsForeignCrop(): void {

		$eSequence = $this->getSequenceComplete();

		$eCropOther = $this->getCrops($this->createSequence(1, 'Autre itinéraire du décor'))->first();

		$this->assertTrue($eCropOther->notEmpty(), 'une autre culture existe dans la structure');

		$eAction = \work\ActionLib::getByStructure($this->eStructure, fqn: ACTION_RECOLTE);

		$response = $this->callApi('POST', 'sequenceFlow', body: [
			'sequence' => $eSequence['id'],
			'crop' => $eCropOther['id'],
			'action' => $eAction['id'],
			'methods' => [],
			'tools' => [],
			'description' => NULL,
			'fertilizer' => NULL,
			'seasonOnly' => NULL,
			'seasonStart' => NULL,
			'seasonStop' => NULL,
			'weekOnly' => 20,
			'yearOnly' => 0,
			'weekStart' => NULL,
			'yearStart' => NULL,
			'weekStop' => NULL,
			'yearStop' => NULL,
			'frequency' => NULL
		]);

		$this->assertEquals(404, $response['status']);
		$this->assertEquals('unknown_crop', $response['body'][0]['code'] ?? NULL);

	}

	/**
	 * L'espèce que POST /sequence crée avec l'itinéraire, comme l'intégrateur du bac à sable l'a
	 * relue le 25/11.
	 */
	private function getCropCreatedWithSequence(string $use = Sequence::BED): array {

		$create = $this->callApi('POST', 'sequence', body: [
			'name' => 'Itinéraire de test API '.uniqid(),
			'cycle' => Sequence::ANNUAL,
			'perennialLifetime' => NULL,
			'description' => NULL,
			'use' => $use,
			'bedWidth' => ($use === Sequence::BED) ? 80 : NULL,
			'alleyWidth' => ($use === Sequence::BED) ? 40 : NULL,
			'plantsList' => [$this->createPlant()['id']]
		]);

		$this->assertEquals(201, $create['status'], json_encode($create['body']));

		$crops = $this->callApi('GET', 'sequence/{id}/cropsList', get: ['id' => $create['body']['id']]);

		return $crops['body']['list'][0];

	}

	/**
	 * Signalé sur le bac à sable le 25/11 : « PUT /sequenceCrop/{id} → 500 internal_error, quelle que
	 * soit la propriété ». La ressource chargeait l'espèce sans les colonnes de son itinéraire, que
	 * Crop::build() lit (`sequence[use]`). Une propriété seule passe, et une propriété d'un groupe que
	 * CropLib::update() ou la répartition des variétés lient est refusée par son groupe, plus par une
	 * exception.
	 */
	public function testCropUpdateEachProperty(): void {

		$crop = $this->getCropCreatedWithSequence();
		$get = ['id' => $crop['id']];

		$seedling = $this->callApi('PUT', 'sequenceCrop/{id}', body: [
			'properties' => ['seedling'],
			'seedling' => Crop::YOUNG_PLANT_BOUGHT
		], get: $get);

		$this->assertEquals(200, $seedling['status'], json_encode($seedling['body']));
		$this->assertEquals(Crop::YOUNG_PLANT_BOUGHT, $seedling['body']['seedling'] ?? NULL);

		$yield = $this->callApi('PUT', 'sequenceCrop/{id}', body: [
			'properties' => ['mainUnit', 'yieldExpected'],
			'mainUnit' => Crop::KG,
			'yieldExpected' => 2.5
		], get: $get);

		$this->assertEquals(200, $yield['status'], json_encode($yield['body']));
		$this->assertEquals(2.5, $yield['body']['yieldExpected'] ?? NULL);

		foreach(['density' => 'distance, density, rows, plantSpacing, rowSpacing', 'varieties' => 'plant, varieties'] as $property => $group) {

			$alone = $this->callApi('PUT', 'sequenceCrop/{id}', body: [
				'properties' => [$property],
				$property => $crop[$property]
			], get: $get);

			$this->assertEquals(400, $alone['status'], $property.' '.json_encode($alone['body']));
			$this->assertEquals('property_together', $alone['body'][0]['code'] ?? NULL);
			$this->assertTrue(str_contains($alone['body'][0]['message'] ?? '', $group), json_encode($alone['body']));

		}

		$density = $this->callApi('PUT', 'sequenceCrop/{id}', body: [
			'properties' => ['distance', 'density', 'rows', 'plantSpacing', 'rowSpacing'],
			'distance' => Crop::DENSITY,
			'density' => 12,
			'rows' => NULL,
			'plantSpacing' => NULL,
			'rowSpacing' => NULL
		], get: $get);

		$this->assertEquals(200, $density['status'], json_encode($density['body']));
		$this->assertEquals(12.0, $density['body']['density'] ?? NULL);

		$varieties = $this->callApi('PUT', 'sequenceCrop/{id}', body: [
			'properties' => ['plant', 'varieties'],
			'plant' => $crop['plant'],
			'varieties' => [['variety' => NULL, 'partPercent' => 100]]
		], get: $get);

		$this->assertEquals(200, $varieties['status'], json_encode($varieties['body']));
		$this->assertEquals(1, count($varieties['body']['varieties'] ?? []));
		$this->assertEquals(100.0, $varieties['body']['varieties'][0]['partPercent'] ?? NULL);

	}

	/**
	 * Une répartition ou des implantations qui ne sont pas un tableau sont refusées, et les implantations
	 * se modifient seules. Relevé par le tour des routes d'écriture (dev\ApiWriteTourTest) : les
	 * étapes de ces deux champs déclaraient un tableau, et une chaîne faisait lever PHP ; CropLib::update()
	 * écrivait ensuite une requête sans colonne.
	 */
	public function testCropRejectsWrongShapes(): void {

		$crop = $this->getCropCreatedWithSequence();

		$varieties = $this->callApi('PUT', 'sequenceCrop/{id}', body: [
			'properties' => ['plant', 'varieties'],
			'plant' => $crop['plant'],
			'varieties' => 'x'
		], get: ['id' => $crop['id']]);

		$this->assertEquals(400, $varieties['status'], json_encode($varieties['body']));
		$this->assertEquals('Crop::varieties.list', $varieties['body'][0]['code'] ?? NULL);

		// Une variété d'un autre type était convertie en chaîne, avec l'avertissement « Array to string »
		$warnings = \dev\ErrorPhpLib::countErrors();

		$variety = $this->callApi('PUT', 'sequenceCrop/{id}', body: [
			'properties' => ['plant', 'varieties'],
			'plant' => $crop['plant'],
			'varieties' => [['variety' => ['x'], 'partPercent' => 100]]
		], get: ['id' => $crop['id']]);

		$this->assertEquals(400, $variety['status'], json_encode($variety['body']));
		$this->assertEquals('Crop::varieties.type', $variety['body'][0]['code'] ?? NULL);
		$this->assertEquals(0, \dev\ErrorPhpLib::countErrors() - $warnings, 'aucun avertissement PHP');

		// L'espèce prend l'implantation dont les étapes suivent : une étape datée d'une autre est refusée avant sa forme
		$this->callApi('PUT', 'sequenceCrop/{id}', body: ['properties' => ['seedling', 'seedlingSeeds'], 'seedling' => Crop::YOUNG_PLANT_BOUGHT, 'seedlingSeeds' => NULL], get: ['id' => $crop['id']]);

		// Une étape qui n'est pas un objet, ou une semaine illisible, recevait le message d'une semaine hors de
		// l'itinéraire. L'écran envoie, pour une semaine que l'itinéraire n'a pas, une année qui n'en est pas une
		foreach([
			'un texte' => ['x', 'Crop::actions.type'],
			'une étape en texte' => [[ACTION_PLANTATION => '2026-W18'], 'Crop::actions.type'],
			'une semaine sans son W' => [[ACTION_PLANTATION => ['week' => '2026-18', 'year' => 0]], 'Crop::actions.type'],
			'une semaine en nombre' => [[ACTION_PLANTATION => ['week' => 18, 'year' => 0]], 'Crop::actions.type'],
			'une année hors de l\'itinéraire' => [[ACTION_PLANTATION => ['week' => '2026-W18', 'year' => 2026]], 'Crop::actions.check'],
			'une semaine illisible de l\'écran' => [[ACTION_PLANTATION => ['week' => 'x', 'year' => 2]], 'Crop::actions.check'],
		] as $label => [$actions, $code]) {

			$response = $this->callApi('PUT', 'sequenceCrop/{id}', body: ['properties' => ['actions'], 'actions' => $actions], get: ['id' => $crop['id']]);

			$this->assertEquals([400, [$code]], [$response['status'], array_column($response['body'], 'code')], $label.' : '.json_encode($response['body']));
			$this->assertEquals([
				'Crop::actions.type' => 'Envoyez chaque étape d\'implantation dans un objet, avec sa semaine dans week, au format AAAA-Wss. Dans year, 0 est l\'année de la série, -1 la précédente et 1 la suivante.',
				'Crop::actions.check' => 'Une semaine d\'implantation sort des années que couvre l\'itinéraire technique.',
			][$code], $response['body'][0]['message'] ?? NULL, $label);

		}

		// Les implantations seules ne laissent aucune colonne à écrire, ce qui faisait une requête vide
		$alone = $this->callApi('PUT', 'sequenceCrop/{id}', body: [
			'properties' => ['actions'],
			'actions' => [ACTION_PLANTATION => ['week' => '2026-W10', 'year' => 0]]
		], get: ['id' => $crop['id']]);

		$this->assertEquals(200, $alone['status'], json_encode($alone['body']));
		$this->assertEquals([ACTION_PLANTATION => [10, 0]], $this->getActions(new Crop(['id' => $crop['id']])), 'la plantation est posée');

	}

	/** Les interventions de l'espèce `$eCrop`, leur semaine et leur année sous leur action. */
	private function getActions(Crop $eCrop): array {

		return array_column(Flow::model()
			->select(['weekOnly', 'yearOnly', 'action' => ['fqn']])
			->whereCrop($eCrop)
			->sort(['id' => SORT_ASC])
			->getCollection()
			->makeArray(fn(Flow $eFlow) => [$eFlow['action']['fqn'], [$eFlow['weekOnly'], $eFlow['yearOnly']]]), 1, 0);

	}

	/**
	 * Une étape que l'implantation ne connait pas (`semis_direct`), ou une clé mal écrite dans une étape, est refusée en
	 * nommant sa place, et rien ne s'écrit. L'espèce naissait sans son intervention, ou avec elle la mauvaise année quand
	 * `year` était mal écrit, derrière un 2xx (relevé le 2026-12-25).
	 */
	public function testCropRefusesUnknownActionKey(): void {

		$eSequence = $this->createSequence(1);
		$week = ['week' => '2026-W12', 'year' => -1];

		$body = ['seedling' => Crop::SOWING, 'seedlingSeeds' => 1] + $this->getCropBody($eSequence, $this->createPlant());
		$crop = $this->callApi('POST', 'sequenceCrop', body: ['plant' => $this->createPlant()['id']] + $body)['body'];
		$eCrop = new Crop(['id' => $crop['id']]);

		$routes = [
			'POST' => fn(array $actions): array => $this->callApi('POST', 'sequenceCrop', body: ['actions' => $actions] + $body),
			'PUT' => fn(array $actions): array => $this->callApi('PUT', 'sequenceCrop/{id}', body: ['plant' => $crop['plant'], 'actions' => $actions, 'yieldExpected' => 3] + array_diff_key($body, ['sequence' => TRUE]), get: ['id' => $crop['id']]),
			'PUT de actions seule' => fn(array $actions): array => $this->callApi('PUT', 'sequenceCrop/{id}', body: ['properties' => ['actions'], 'actions' => $actions], get: ['id' => $crop['id']]),
		];

		$read = fn(): array => [$this->getCrops($eSequence)->count(), $this->getActions($eCrop), $this->callApi('GET', 'sequenceCrop/{id}', get: ['id' => $crop['id']])['body']['yieldExpected']];

		$this->assertEquals([2, [], NULL], $read(), 'l\'espèce modifiée n\'a ni intervention ni rendement');

		foreach($routes as $route => $write) {

			foreach([
				'une étape mal écrite' => [['semis_direct' => $week], 'actions.semis_direct'],
				'une étape sans son nom' => [[$week], 'actions.0'],
				'year mal écrit' => [[ACTION_SEMIS_DIRECT => ['week' => '2026-W12', 'years' => -1]], 'actions.semis-direct.years'],
				'week mal écrit' => [[ACTION_SEMIS_DIRECT => ['semaine' => '2026-W12', 'year' => -1]], 'actions.semis-direct.semaine'],
			] as $label => [$actions, $property]) {

				$response = $write($actions);

				$this->assertEquals([400, ['property_unknown']], [$response['status'], array_column($response['body'], 'code')], $route.', '.$label.' : '.json_encode($response['body']));
				$this->assertEquals('La propriété '.$property.' n\'existe pas', $response['body'][0]['message'] ?? NULL, $route.', '.$label);
				$this->assertEquals([2, [], NULL], $read(), $route.', '.$label.', rien n\'est écrit');

			}

		}

		// Des étapes que `properties` ne nomme pas ne seraient pas créées
		$response = $this->callApi('PUT', 'sequenceCrop/{id}', body: ['properties' => ['mainUnit', 'yieldExpected'], 'mainUnit' => Crop::BUNCH, 'yieldExpected' => 3, 'actions' => [ACTION_SEMIS_DIRECT => $week]], get: ['id' => $crop['id']]);

		$this->assertEquals([400, ['property_not_written']], [$response['status'], array_column($response['body'], 'code')], json_encode($response['body']));
		$this->assertTrue(str_contains($response['body'][0]['message'] ?? '', 'actions'), 'le refus nomme la clé');
		$this->assertEquals([2, [], NULL], $read(), 'rien n\'est écrit');

		$response = $routes['PUT de actions seule']([ACTION_SEMIS_DIRECT => $week]);

		$this->assertEquals(200, $response['status'], json_encode($response['body']));
		$this->assertEquals([ACTION_SEMIS_DIRECT => [12, -1]], $this->getActions($eCrop), 'le semis est posé l\'année d\'avant');

	}

	/**
	 * Une étape datée d'une autre implantation est refusée en nommant l'étape, et rien ne s'écrit : elle ne créait aucune
	 * intervention, derrière un 2xx (relevé le 2026-12-26). L'implantation est celle du corps, ou celle de l'espèce quand
	 * `properties` ne la nomme pas. Sans semaine, l'étape passe.
	 */
	public function testCropRefusesActionOfAnotherSeedling(): void {

		$eSequence = $this->createSequence(1);
		$step = ['week' => '2026-W12', 'year' => 0];

		$body = ['seedling' => Crop::SOWING, 'seedlingSeeds' => 1] + $this->getCropBody($eSequence, $this->createPlant());
		$crop = $this->callApi('POST', 'sequenceCrop', body: ['plant' => $this->createPlant()['id']] + $body)['body'];
		$eCrop = new Crop(['id' => $crop['id']]);

		$bodyUpdate = ['plant' => $crop['plant']] + array_diff_key($body, ['sequence' => TRUE]);
		$bought = ['seedling' => Crop::YOUNG_PLANT_BOUGHT, 'seedlingSeeds' => NULL];
		$none = ['seedling' => NULL, 'seedlingSeeds' => NULL];

		$put = fn(array $body): array => $this->callApi('PUT', 'sequenceCrop/{id}', body: $body, get: ['id' => $crop['id']]);
		$read = fn(): array => [$this->getCrops($eSequence)->count(), $this->getActions($eCrop), $this->callApi('GET', 'sequenceCrop/{id}', get: ['id' => $crop['id']])['body']['seedling']];

		foreach([
			'POST, plantation d\'un semis direct' => [fn(array $actions) => $this->callApi('POST', 'sequenceCrop', body: ['actions' => $actions] + $body), [ACTION_SEMIS_DIRECT => $step, ACTION_PLANTATION => $step], [ACTION_PLANTATION]],
			'POST, sans implantation' => [fn(array $actions) => $this->callApi('POST', 'sequenceCrop', body: ['actions' => $actions] + $none + $body), [ACTION_SEMIS_DIRECT => $step], [ACTION_SEMIS_DIRECT]],
			'PUT, implantation vide' => [fn(array $actions) => $put(['actions' => $actions, 'seedling' => ''] + $none + $bodyUpdate), [ACTION_PLANTATION => $step], [ACTION_PLANTATION]],
			'PUT, semis d\'un plant acheté' => [fn(array $actions) => $put(['actions' => $actions] + $bought + $bodyUpdate), [ACTION_SEMIS_DIRECT => $step, ACTION_SEMIS_PEPINIERE => $step, ACTION_PLANTATION => $step], [ACTION_SEMIS_DIRECT, ACTION_SEMIS_PEPINIERE]],
			'PUT de l\'implantation et des étapes' => [fn(array $actions) => $put(['properties' => ['seedling', 'seedlingSeeds', 'actions'], 'actions' => $actions] + $bought), [ACTION_SEMIS_DIRECT => $step], [ACTION_SEMIS_DIRECT]],
			'PUT de actions seule' => [fn(array $actions) => $put(['properties' => ['actions'], 'actions' => $actions]), [ACTION_SEMIS_DIRECT => $step, ACTION_PLANTATION => $step], [ACTION_PLANTATION]],
		] as $label => [$write, $actions, $refused]) {

			$response = $write($actions);

			$this->assertEquals([400, array_fill(0, count($refused), 'Crop::actions.unavailable')], [$response['status'], array_column($response['body'], 'code')], $label.' : '.json_encode($response['body']));
			$this->assertEquals(
				array_map(fn(string $fqn) => 'actions.'.$fqn.' ne correspond pas à seedling. Envoyez semis-direct pour sowing, semis-pepiniere et plantation pour young-plant, plantation pour young-plant-bought, et aucune étape pour null.', $refused),
				array_column($response['body'], 'message'),
				$label
			);
			$this->assertEquals([2, [], Crop::SOWING], $read(), $label.', rien n\'est écrit');

		}

		foreach(['null' => NULL, 'vide' => ['week' => '', 'year' => 0], 'sans week' => ['year' => 0]] as $label => $empty) {

			$response = $put(['properties' => ['actions'], 'actions' => [ACTION_SEMIS_DIRECT => $step, ACTION_SEMIS_PEPINIERE => $empty, ACTION_PLANTATION => $empty]]);

			$this->assertEquals(200, $response['status'], $label.' : '.json_encode($response['body']));
			$this->assertEquals([ACTION_SEMIS_DIRECT => [12, 0]], $this->getActions($eCrop), $label.', le semis seul est posé');

		}

		// Sans son implantation, l'espèce est refusée pour elle, et non pour ses étapes
		$response = $this->callApi('POST', 'sequenceCrop', body: ['actions' => [ACTION_PLANTATION => $step]] + array_diff_key($body, ['seedling' => TRUE]));

		$this->assertEquals([400, ['Crop::seedling.missing']], [$response['status'], array_column($response['body'], 'code')], json_encode($response['body']));

	}

	/** Chaque intervention de l'espèce `$eCrop` sur sa ligne : une étape posée deux fois y est deux fois. */
	private function getSteps(Crop $eCrop): array {

		return Flow::model()
			->select(['weekOnly', 'yearOnly', 'action' => ['fqn']])
			->whereCrop($eCrop)
			->sort(['id' => SORT_ASC])
			->getCollection()
			->makeArray(fn(Flow $eFlow) => [$eFlow['action']['fqn'], $eFlow['weekOnly'], $eFlow['yearOnly']]);

	}

	/**
	 * La même demande envoyée deux fois donne le même itinéraire. Chaque envoi ajoutait une intervention par étape : un
	 * client qui renvoyait sa demande faute de réponse avait deux semis (relevé le 2026-12-26).
	 */
	public function testCropActionsSentTwiceAreWrittenOnce(): void {

		$week = fn(int $number, int $year = 0): array => ['week' => sprintf('2026-W%02d', $number), 'year' => $year];

		foreach([
			[Sequence::ANNUAL, Crop::SOWING, 1, [ACTION_SEMIS_DIRECT => $week(40, -1)], [[ACTION_SEMIS_DIRECT, 40, -1]]],
			[Sequence::ANNUAL, Crop::YOUNG_PLANT, 1, [ACTION_SEMIS_PEPINIERE => $week(10), ACTION_PLANTATION => $week(15)], [[ACTION_SEMIS_PEPINIERE, 10, 0], [ACTION_PLANTATION, 15, 0]]],
			[Sequence::PERENNIAL, Crop::YOUNG_PLANT_BOUGHT, NULL, [ACTION_PLANTATION => $week(15)], [[ACTION_PLANTATION, 15, NULL]]],
		] as [$cycle, $seedling, $seedlingSeeds, $actions, $expected]) {

			$sequence = $this->callApi('POST', 'sequence', body: [
				'name' => 'Itinéraire renvoyé',
				'cycle' => $cycle,
				'perennialLifetime' => ($cycle === Sequence::PERENNIAL) ? 5 : NULL,
				'description' => NULL,
				'use' => Sequence::BLOCK,
				'bedWidth' => NULL,
				'alleyWidth' => NULL,
				'plantsList' => [$this->createPlant()['id']]
			])['body'];

			$body = ['seedling' => $seedling, 'seedlingSeeds' => $seedlingSeeds, 'actions' => $actions] + $this->getCropBody(new Sequence(['id' => $sequence['id']]), $this->createPlant());
			$label = $cycle.', '.$seedling;

			$eCrop = new Crop(['id' => $this->callApi('POST', 'sequenceCrop', body: ['actions' => []] + $body)['body']['id']]);

			$this->assertEquals([], $this->getSteps($eCrop), $label.', l\'espèce nait sans intervention');

			foreach([
				'le premier envoi' => array_diff_key($body, ['sequence' => TRUE]),
				'le même envoi' => array_diff_key($body, ['sequence' => TRUE]),
				'les étapes seules' => ['properties' => ['actions'], 'actions' => $actions],
			] as $send => $bodyUpdate) {

				$response = $this->callApi('PUT', 'sequenceCrop/{id}', body: $bodyUpdate, get: ['id' => $eCrop['id']]);

				$this->assertEquals(200, $response['status'], $label.', '.$send.' : '.json_encode($response['body']));
				$this->assertEquals($expected, $this->getSteps($eCrop), $label.', '.$send);

			}

		}

	}

	/**
	 * Une étape envoyée à une autre semaine déplace son intervention, comme la frise de Modifier l'itinéraire : les autres
	 * interventions de l'espèce suivent la plantation, pas la pépinière, et une intervention commune à l'itinéraire suit la
	 * première espèce. La récolte et les autres espèces ne bougent pas, une étape que le corps ne date pas non plus.
	 */
	public function testCropActionSentAtAnotherWeekIsMoved(): void {

		$eSequence = $this->createSequence(2);
		$cCrop = $this->getCrops($eSequence);
		$eCrop = $cCrop->first();
		$eCropOther = $cCrop->last();

		foreach([$eCrop, $eCropOther] as $eCropUpdate) {
			Crop::model()->update($eCropUpdate, ['seedling' => Crop::YOUNG_PLANT, 'seedlingSeeds' => 1]);
			$this->createFlow($eSequence, $eCropUpdate, ACTION_SEMIS_PEPINIERE, 10);
			$this->createFlow($eSequence, $eCropUpdate, ACTION_PLANTATION, 15);
			$this->createFlow($eSequence, $eCropUpdate, ACTION_FERTILISATION, 13);
			$this->createFlow($eSequence, $eCropUpdate, ACTION_RECOLTE, 30);
		}

		$eFlowShared = $this->createFlow($eSequence, new Crop(), ACTION_FERTILISATION, 5);

		$put = fn(Crop $eCropUpdate, array $actions): array => $this->callApi('PUT', 'sequenceCrop/{id}', body: ['properties' => ['actions'], 'actions' => $actions], get: ['id' => $eCropUpdate['id']]);
		$getWeeks = fn(): array => [
			array_column($this->getSteps($eCrop), 1),
			array_column($this->getSteps($eCropOther), 1),
			Flow::model()->select('weekOnly')->whereId($eFlowShared['id'])->get()['weekOnly']
		];

		$this->assertEquals([[10, 15, 13, 30], [10, 15, 13, 30], 5], $getWeeks(), 'le décor : pépinière, plantation, fertilisation et récolte de chaque espèce, puis la fertilisation commune');

		foreach([
			'la plantation deux semaines plus tard' => [$eCrop, [ACTION_PLANTATION => ['week' => '2026-W17', 'year' => 0]], [[10, 17, 15, 30], [10, 15, 13, 30], 7]],
			'la même plantation' => [$eCrop, [ACTION_PLANTATION => ['week' => '2026-W17', 'year' => 0]], [[10, 17, 15, 30], [10, 15, 13, 30], 7]],
			'une étape à null et une sans semaine' => [$eCrop, [ACTION_SEMIS_PEPINIERE => NULL, ACTION_PLANTATION => ['week' => '', 'year' => 0]], [[10, 17, 15, 30], [10, 15, 13, 30], 7]],
			'aucune étape' => [$eCrop, [], [[10, 17, 15, 30], [10, 15, 13, 30], 7]],
			'la pépinière seule' => [$eCrop, [ACTION_SEMIS_PEPINIERE => ['week' => '2026-W09', 'year' => 0]], [[9, 17, 15, 30], [10, 15, 13, 30], 7]],
			'la plantation de la seconde espèce' => [$eCropOther, [ACTION_PLANTATION => ['week' => '2026-W14', 'year' => 0]], [[9, 17, 15, 30], [10, 14, 12, 30], 7]],
		] as $label => [$eCropUpdate, $actions, $expected]) {

			$response = $put($eCropUpdate, $actions);

			$this->assertEquals(200, $response['status'], $label.' : '.json_encode($response['body']));
			$this->assertEquals($expected, $getWeeks(), $label);
			$this->assertEquals($expected[$eCropUpdate->is($eCrop) ? 0 : 1][1], $response['body']['startWeek'], $label.', l\'espèce commence à sa plantation');

		}

	}

	/**
	 * Une espèce modifiée sans étape à poser n'écrit pas les autres espèces de l'itinéraire : deux demandes simultanées
	 * sur deux espèces se bloqueraient l'une l'autre. La semaine de départ de la seconde, faussée ici, est le témoin que
	 * le recalcul de l'itinéraire réécrirait.
	 */
	public function testCropWithoutActionsLeavesTheOtherCrops(): void {

		$eSequence = $this->createSequence(2);
		$cCrop = $this->getCrops($eSequence);
		$eCrop = $cCrop->first();
		$eCropOther = $cCrop->last();

		Crop::model()->update($eCrop, ['seedling' => Crop::YOUNG_PLANT_BOUGHT]);
		$this->createFlow($eSequence, $eCropOther, ACTION_PLANTATION, 15);
		Crop::model()->update($eCropOther, ['startWeek' => 1]);

		$getWitness = fn(): int => Crop::model()->select('startWeek')->whereId($eCropOther['id'])->get()['startWeek'];

		foreach([
			'une liste vide' => [[], 1],
			'une étape à null' => [[ACTION_PLANTATION => NULL], 1],
			'une plantation' => [[ACTION_PLANTATION => ['week' => '2026-W12', 'year' => 0]], 15],
		] as $label => [$actions, $expected]) {

			$response = $this->callApi('PUT', 'sequenceCrop/{id}', body: ['properties' => ['actions', 'yieldExpected', 'mainUnit'], 'actions' => $actions, 'mainUnit' => Crop::KG, 'yieldExpected' => 3], get: ['id' => $eCrop['id']]);

			$this->assertEquals(200, $response['status'], $label.' : '.json_encode($response['body']));
			$this->assertEquals($expected, $getWitness(), $label);

		}

	}

	/**
	 * Dans un itinéraire pérenne, la plantation envoyée est celle de la première saison : elle se déplace avec la
	 * fertilisation de cette saison, et la replantation d'une autre saison reste où elle est.
	 */
	public function testPerennialCropMovesItsFirstSeason(): void {

		$eSequence = $this->createSequence(1);
		$eCrop = $this->getCrops($eSequence)->first();

		Sequence::model()->update($eSequence, ['cycle' => Sequence::PERENNIAL, 'perennialLifetime' => 5]);
		Crop::model()->update($eCrop, ['seedling' => Crop::YOUNG_PLANT_BOUGHT]);

		foreach([[ACTION_PLANTATION, 15, 1], [ACTION_FERTILISATION, 13, 1], [ACTION_PLANTATION, 15, 3], [ACTION_FERTILISATION, 13, 3]] as [$action, $week, $season]) {
			Flow::model()->update($this->createFlow($eSequence, $eCrop, $action, $week), ['yearOnly' => NULL, 'seasonOnly' => $season]);
		}

		$getFlows = fn(): array => Flow::model()
			->select(['weekOnly', 'seasonOnly', 'action' => ['fqn']])
			->whereCrop($eCrop)
			->sort(['id' => SORT_ASC])
			->getCollection()
			->makeArray(fn(Flow $eFlow) => [$eFlow['action']['fqn'], $eFlow['weekOnly'], $eFlow['seasonOnly']]);

		foreach(['deux semaines plus tard', 'la même demande'] as $label) {

			$response = $this->callApi('PUT', 'sequenceCrop/{id}', body: ['properties' => ['actions'], 'actions' => [ACTION_PLANTATION => ['week' => '2026-W17', 'year' => 0]]], get: ['id' => $eCrop['id']]);

			$this->assertEquals(200, $response['status'], $label.' : '.json_encode($response['body']));
			$this->assertEquals([[ACTION_PLANTATION, 17, 1], [ACTION_FERTILISATION, 15, 1], [ACTION_PLANTATION, 15, 3], [ACTION_FERTILISATION, 13, 3]], $getFlows(), $label);

		}

	}

	/**
	 * Une étape à déplacer que plusieurs interventions portent, ou une période, est refusée en la nommant, et aucune ne
	 * bouge. L'étape déjà à la semaine envoyée passe, et la même demande est acceptée quand il ne reste qu'une intervention.
	 */
	public function testCropActionWithSeveralFlowsIsNotMoved(): void {

		$eSequence = $this->createSequence(1);
		$eCrop = $this->getCrops($eSequence)->first();

		Crop::model()->update($eCrop, ['seedling' => Crop::YOUNG_PLANT_BOUGHT]);
		$eFlow = $this->createFlow($eSequence, $eCrop, ACTION_PLANTATION, 15);
		$eFlowSecond = $this->createFlow($eSequence, $eCrop, ACTION_PLANTATION, 18);

		$put = fn(string $week, int $year = 0): array => $this->callApi('PUT', 'sequenceCrop/{id}', body: ['properties' => ['actions'], 'actions' => [ACTION_PLANTATION => ['week' => $week, 'year' => $year]]], get: ['id' => $eCrop['id']]);

		$assertRefused = function(string $week, int $year, array $steps, string $label) use($put, $eCrop): void {

			$response = $put($week, $year);

			$this->assertEquals([400, ['Crop::actions.several']], [$response['status'], array_column($response['body'], 'code')], $label.' : '.json_encode($response['body']));
			$this->assertEquals('L\'espèce a plusieurs interventions pour actions.plantation, ou une intervention sur une période. Modifiez avec sequenceFlow celle que vous voulez déplacer.', $response['body'][0]['message'] ?? NULL, $label);
			$this->assertEquals($steps, $this->getSteps($eCrop), $label.', aucune ne bouge');

		};

		$steps = [[ACTION_PLANTATION, 15, 0], [ACTION_PLANTATION, 18, 0]];

		$assertRefused('2026-W20', 0, $steps, 'deux plantations, une troisième semaine');
		$assertRefused('2026-W18', 1, $steps, 'deux plantations, une autre année');

		$this->assertEquals(200, $put('2026-W18')['status'], 'une plantation est déjà à la semaine envoyée');
		$this->assertEquals($steps, $this->getSteps($eCrop), 'la même semaine, les deux plantations restent');

		FlowLib::delete($eFlow);
		Flow::model()->update($eFlowSecond, ['weekOnly' => NULL, 'yearOnly' => NULL, 'weekStart' => 18, 'yearStart' => 0, 'weekStop' => 22, 'yearStop' => 0, 'frequency' => Flow::W1]);

		$assertRefused('2026-W18', 0, [[ACTION_PLANTATION, NULL, NULL]], 'une plantation sur une période');

		Flow::model()->update($eFlowSecond, ['weekOnly' => 18, 'yearOnly' => 0, 'weekStart' => NULL, 'yearStart' => NULL, 'weekStop' => NULL, 'yearStop' => NULL, 'frequency' => NULL]);

		$this->assertEquals(200, $put('2026-W20')['status']);
		$this->assertEquals([[ACTION_PLANTATION, 20, 0]], $this->getSteps($eCrop), 'une seule plantation se déplace');

	}

	/**
	 * Une plantation déplacée trop loin d'un coup, ou qui ferait sortir de l'itinéraire une intervention de l'espèce, est
	 * refusée comme dans Modifier l'itinéraire. La route défait alors ce que le Lib a écrit (`ApiRoute::endTransactionOf()`),
	 * sauf sous la transaction d'un test : seul le refus se lit ici.
	 */
	public function testCropActionTooFarIsRefused(): void {

		foreach([
			'trente semaines d\'un coup' => [40, 0, '2026-W45', 'Flow::increment.check'],
			'une fertilisation en fin d\'itinéraire' => [20, 1, '2026-W25', 'Flow::weekTooLateAnnual'],
		] as $label => [$weekFollowing, $yearFollowing, $week, $code]) {

			$eSequence = $this->createSequence(1);
			$eCrop = $this->getCrops($eSequence)->first();

			Crop::model()->update($eCrop, ['seedling' => Crop::YOUNG_PLANT_BOUGHT]);
			$this->createFlow($eSequence, $eCrop, ACTION_PLANTATION, 15);
			Flow::model()->update($this->createFlow($eSequence, $eCrop, ACTION_FERTILISATION, $weekFollowing), ['yearOnly' => $yearFollowing]);

			$response = $this->callApi('PUT', 'sequenceCrop/{id}', body: ['properties' => ['actions'], 'actions' => [ACTION_PLANTATION => ['week' => $week, 'year' => 0]]], get: ['id' => $eCrop['id']]);

			$this->assertEquals([400, [$code]], [$response['status'], array_column($response['body'], 'code')], $label.' : '.json_encode($response['body']));
			$this->assertTrue(($response['body'][0]['message'] ?? '') !== '', $label.', le refus a un message');

		}

	}

	/** Une espèce relue se renvoie et se recrée avec les étapes de son implantation, que la lecture ne rend pas. */
	public function testReadCropIsAcceptedWithItsActions(): void {

		$plantation = ['week' => '2026-W15', 'year' => 0];

		foreach([
			[NULL, NULL, [], []],
			[Crop::SOWING, 1, [ACTION_SEMIS_DIRECT => ['week' => '2026-W12', 'year' => 1]], [ACTION_SEMIS_DIRECT => [12, 1]]],
			[Crop::YOUNG_PLANT, 1, [ACTION_SEMIS_PEPINIERE => ['week' => '2026-W50', 'year' => -1], ACTION_PLANTATION => $plantation], [ACTION_SEMIS_PEPINIERE => [50, -1], ACTION_PLANTATION => [15, 0]]],
			[Crop::YOUNG_PLANT_BOUGHT, NULL, [ACTION_PLANTATION => $plantation], [ACTION_PLANTATION => [15, 0]]],
		] as [$seedling, $seedlingSeeds, $actions, $expected]) {

			$body = ['seedling' => $seedling, 'seedlingSeeds' => $seedlingSeeds] + $this->getCropBody($this->createSequence(1), $this->createPlant());
			$create = $this->callApi('POST', 'sequenceCrop', body: $body);

			$this->assertEquals(201, $create['status'], $seedling.' : '.json_encode($create['body']));

			$read = ['actions' => $actions] + array_intersect_key($this->callApi('GET', 'sequenceCrop/{id}', get: ['id' => $create['body']['id']])['body'], $body);

			$update = $this->callApi('PUT', 'sequenceCrop/{id}', body: array_diff_key($read, ['sequence' => TRUE]), get: ['id' => $create['body']['id']]);

			$this->assertEquals(200, $update['status'], $seedling.' : '.json_encode($update['body']));
			$this->assertEquals($expected, $this->getActions(new Crop(['id' => $create['body']['id']])), $seedling.', l\'espèce relue prend ses étapes');

			$again = $this->callApi('POST', 'sequenceCrop', body: ['sequence' => $this->createSequence(1)['id']] + $read);

			$this->assertEquals(201, $again['status'], $seedling.' : '.json_encode($again['body']));
			$this->assertEquals($expected, $this->getActions(new Crop(['id' => $again['body']['id'] ?? 0])), $seedling.', l\'espèce recréée a ses étapes');

		}

	}

	/** Le corps complet, relu par GET puis renvoyé tel quel, est accepté. */
	public function testCropUpdateWithReadBody(): void {

		$crop = $this->getCropCreatedWithSequence();

		$body = $crop;
		unset($body['id'], $body['sequence']);
		$body['varieties'] = [['variety' => NULL, 'partPercent' => 100]];
		$body['actions'] = [];

		$update = $this->callApi('PUT', 'sequenceCrop/{id}', body: $body, get: ['id' => $crop['id']]);

		$this->assertEquals(200, $update['status'], json_encode($update['body']));

		$read = $this->callApi('GET', 'sequenceCrop/{id}', get: ['id' => $crop['id']]);
		$body = array_intersect_key($read['body'], $body) + ['actions' => []];

		$again = $this->callApi('PUT', 'sequenceCrop/{id}', body: $body, get: ['id' => $crop['id']]);

		$this->assertEquals(200, $again['status'], json_encode($again['body']));
		$withoutId = fn(array $slices) => array_map(fn(array $slice) => array_diff_key($slice, ['id' => TRUE]), $slices);

		$this->assertEquals($withoutId($read['body']['varieties']), $withoutId($again['body']['varieties'] ?? []), 'la répartition relue se renvoie telle quelle');

	}

	/** Une récolte sur la première espèce de l'itinéraire : une récolte sans espèce est refusée (`Flow::crop.empty`). */
	private function getFlowBody(Sequence $eSequence, array $period): array {

		return $period + [
			'sequence' => $eSequence['id'],
			'crop' => $this->getCrops($eSequence)->first()['id'],
			'action' => \work\ActionLib::getByStructure($this->eStructure, fqn: ACTION_RECOLTE)['id'],
			'methods' => [],
			'tools' => [],
			'products' => [],
			'description' => NULL,
			'fertilizer' => NULL,
			'seasonOnly' => NULL,
			'seasonStart' => NULL,
			'seasonStop' => NULL,
			'weekOnly' => NULL,
			'yearOnly' => NULL,
			'weekStart' => NULL,
			'yearStart' => NULL,
			'weekStop' => NULL,
			'yearStop' => NULL,
			'frequency' => NULL
		];

	}

	/**
	 * Signalé sur le bac à sable le 25/11 : POST /sequenceFlow rendait toujours « Merci d'indiquer une
	 * semaine de début », la construction lisant la semaine sous `weekOnlyWeek` et la fenêtre sous
	 * `period`, deux noms du formulaire. La fenêtre se déduit du champ qui porte une valeur.
	 */
	public function testFlowCreateReadsWeeks(): void {

		$eSequence = $this->getSequenceComplete();

		$only = $this->callApi('POST', 'sequenceFlow', body: $this->getFlowBody($eSequence, [
			'weekOnly' => 8,
			'yearOnly' => 0
		]));

		$this->assertEquals(201, $only['status'], json_encode($only['body']));
		$this->assertEquals(8, $only['body']['weekOnly'] ?? NULL);
		$this->assertEquals(0, $only['body']['yearOnly'] ?? NULL);

		$interval = $this->callApi('POST', 'sequenceFlow', body: $this->getFlowBody($eSequence, [
			'weekStart' => 10,
			'yearStart' => 0,
			'weekStop' => 32,
			'yearStop' => 0,
			'frequency' => Flow::W1
		]));

		$this->assertEquals(201, $interval['status'], json_encode($interval['body']));
		$this->assertEquals([NULL, 10, 32, Flow::W1], [$interval['body']['weekOnly'], $interval['body']['weekStart'], $interval['body']['weekStop'], $interval['body']['frequency']]);

		$empty = $this->callApi('POST', 'sequenceFlow', body: $this->getFlowBody($eSequence, []));

		$this->assertEquals(400, $empty['status']);
		$this->assertEquals('Flow::weekOnly.empty', $empty['body'][0]['code'] ?? NULL);

		$missing = $this->getFlowBody($eSequence, ['weekOnly' => 8, 'yearOnly' => 0]);
		unset($missing['sequence']);

		$response = $this->callApi('POST', 'sequenceFlow', body: $missing);

		$this->assertEquals(400, $response['status']);
		$this->assertEquals('missing_sequence', $response['body'][0]['code'] ?? NULL);

	}

	/** Le nombre et le retrait du matériel se lisent sans s'écrire, comme sur l'intervention d'une série (`series\TaskApi`). */
	public function testFlowToolsQuantityIsReadOnly(): void {

		$eSequence = $this->getSequenceComplete();

		$body = $this->getFlowBody($eSequence, ['weekOnly' => 8, 'yearOnly' => 0]);
		$create = $this->callApi('POST', 'sequenceFlow', body: $body);

		if($this->assertEquals(201, $create['status'], json_encode($create['body'])) === FALSE) {
			return;
		}

		$this->assertTrue(array_key_exists('toolsQuantity', $create['body']) and $create['body']['toolsQuantity'] === NULL, 'aucun nombre');
		$this->assertEquals([], $create['body']['toolsRemoved'] ?? NULL, 'aucun retrait');

		$eTool = new \work\Tool([
			'structure' => $this->eStructure,
			'name' => 'Matériel '.uniqid(),
			'action' => new \work\Action(),
			'stock' => NULL,
			'comment' => NULL,
			'routineName' => NULL,
			'routineValue' => NULL,
		]);
		\work\ToolLib::create($eTool);

		$tool = $eTool['id'];

		// En direct : le décor pose ce qu'un formulaire aurait écrit
		Flow::model()->update(new Flow(['id' => $create['body']['id']]), [
			'tools' => [$tool],
			'toolsQuantity' => [$tool => 25],
			'toolsRemoved' => [$tool],
		]);

		$get = ['id' => $create['body']['id']];
		$read = $this->callApi('GET', 'sequenceFlow/{id}', get: $get);

		$this->assertEquals([[$tool], [$tool => 25], [$tool]], [$read['body']['tools'], $read['body']['toolsQuantity'], $read['body']['toolsRemoved']]);

		foreach(['toolsQuantity' => [$tool => 40], 'toolsRemoved' => []] as $property => $value) {

			$refused = $this->callApi('POST', 'sequenceFlow', body: [$property => $value] + $body);
			$this->assertEquals([400, 'property_not_written'], [$refused['status'], $refused['body'][0]['code'] ?? NULL], $property.' à la création');

			$refused = $this->callApi('PUT', 'sequenceFlow/{id}', body: ['properties' => ['description'], 'description' => 'Refusée', $property => $value], get: $get);
			$this->assertEquals([400, 'property_not_written'], [$refused['status'], $refused['body'][0]['code'] ?? NULL], $property.' changé en modification');

			$refused = $this->callApi('PUT', 'sequenceFlow/{id}', body: ['properties' => [$property], $property => $value], get: $get);
			$this->assertEquals([400, 'property_not_allowed'], [$refused['status'], $refused['body'][0]['code'] ?? NULL], $property.' nommé parmi les propriétés à modifier');

		}

	}

	/**
	 * La modification d'une intervention lisait aussi le cycle de l'itinéraire sans le charger, et un
	 * champ seul de la fenêtre levait `Inseparable properties` : la fenêtre se modifie en entier.
	 */
	public function testFlowUpdate(): void {

		$eSequence = $this->getSequenceComplete();

		$create = $this->callApi('POST', 'sequenceFlow', body: $this->getFlowBody($eSequence, [
			'weekOnly' => 8,
			'yearOnly' => 0
		]));

		$get = ['id' => $create['body']['id']];

		$alone = $this->callApi('PUT', 'sequenceFlow/{id}', body: [
			'properties' => ['weekOnly'],
			'weekOnly' => 9
		], get: $get);

		$this->assertEquals(400, $alone['status'], json_encode($alone['body']));
		$this->assertEquals('property_together', $alone['body'][0]['code'] ?? NULL);

		$period = $this->callApi('PUT', 'sequenceFlow/{id}', body: [
			'properties' => ['weekOnly', 'yearOnly', 'weekStart', 'yearStart', 'weekStop', 'yearStop', 'frequency'],
			'weekOnly' => NULL,
			'yearOnly' => NULL,
			'weekStart' => 12,
			'yearStart' => 0,
			'weekStop' => 20,
			'yearStop' => 0,
			'frequency' => Flow::W2
		], get: $get);

		$this->assertEquals(200, $period['status'], json_encode($period['body']));
		$this->assertEquals([NULL, 12, 20], [$period['body']['weekOnly'], $period['body']['weekStart'], $period['body']['weekStop']]);

		$description = $this->callApi('PUT', 'sequenceFlow/{id}', body: [
			'properties' => ['description'],
			'description' => 'Récolte au couteau'
		], get: $get);

		$this->assertEquals(200, $description['status'], json_encode($description['body']));

		$read = $this->callApi('GET', 'sequenceFlow/{id}', get: $get);
		$body = $read['body'];
		unset($body['id'], $body['sequence'], $body['plant']);

		$full = $this->callApi('PUT', 'sequenceFlow/{id}', body: $body, get: $get);

		$this->assertEquals(200, $full['status'], json_encode($full['body']));

	}

	public function testNotFound(): void {

		$response = $this->callApi('GET', 'sequence/{id}', get: ['id' => 999999999]);

		$this->assertEquals(404, $response['status']);
		$this->assertEquals('not_found', $response['body'][0]['code'] ?? NULL);

	}

}
?>
