<?php
namespace map;

require_once __DIR__.'/../../../base/structure/test/PageReplayFixture.php';

/**
 * La première et la dernière saison d'une parcelle, d'un jardin ou d'une planche sont vides ou parmi les saisons ouvertes de la
 * structure (SeasonLib::acceptSeason()), par l'API comme par les formulaires. Une saison que la structure a retirée reste permise
 * là où le formulaire la propose, sous une parcelle qui la porte. Celles d'un jardin tombent pendant l'exploitation de sa parcelle,
 * celles d'une planche pendant celle de son jardin (SeasonLib::acceptInParent()). Une parcelle ne finit pas avant qu'un de ses
 * jardins ou une de ses planches commence, ni ne commence après la fin de l'un d'eux, et un jardin de même pour ses planches
 * (SeasonLib::whereOutside()). Une planche ne change pas pour un jardin où elle n'aurait plus aucune saison (BedLib::acceptPlot()).
 * Une saison enregistrée se renvoie telle quelle, et reste au menu du formulaire.
 *
 * Le décor est monté par les Lib dans la transaction de la méthode, sur `FixtureLib::F1`, dont le test pose les saisons ouvertes.
 *
 * Lancement : dev/test package=map file=SeasonOpen
 */
class SeasonOpenTest extends \dev\ApiTest {

	use \structure\PageReplayFixture;

	const int FIRST = 2025;
	const int LAST = 2027;

	const string SEVERAL = 'plusieurs planches';

	const array CLOSED = [self::FIRST - 1, self::LAST + 1, 9999];

	protected function getTransactionModel(): \ModuleModel {
		return new ZoneModel();
	}

	public function setUp(): void {

		parent::setUp();

		// Une parcelle et un jardin portent leur auteur (SPECIAL(user)), qu'aucune session ne pose en ligne de commande
		\user\ConnectionLib::setOnline($this->getAdmin());

		// Sans build(), qui n'ouvre qu'une saison à la fois : les cas se jouent sur trois saisons, quelles que soient celles du décor
		ConfigurationLib::updateProperties($this->eStructure, ['seasonFirst' => self::FIRST, 'seasonLast' => self::LAST]);

	}

	/** Le rollback du cas ne défait pas la mémoire de `conf()`. */
	public function tearDown(): void {

		parent::tearDown();

		ConfigurationLib::forget($this->eStructure);

	}

	public function testApiUpdateKeepsToTheOpenSeasons(): void {

		foreach(['bed', 'plot', 'zone'] as $resource) {

			// Un décor par élément : la fin qu'un jardin passe à sa planche retiendrait ensuite le début de la parcelle
			$e = $this->createElements()[$resource];

			foreach(['seasonFirst', 'seasonLast'] as $property) {

				$code = ucfirst($resource).'::'.$property.'.structure';

				foreach(self::CLOSED as $season) {

					$response = $this->putSeasons($resource, $e, [$property => $season]);

					$this->assertEquals([400, [$code]], [$response['status'], $this->getCodes($response)], $resource.', '.$property.' à '.$season);
					$this->assertEquals([NULL, NULL], $this->getStored($e), $resource.', '.$property.' à '.$season.' : rien n\'est écrit');

				}

				$this->assertEquals(AlertUi::getError('Draw::season.check'), AlertUi::getError($code), $code.' : la phrase d\'une saison qui n\'est pas ouverte');

				foreach([self::FIRST, self::LAST, NULL] as $season) {

					$response = $this->putSeasons($resource, $e, [$property => $season]);

					$this->assertEquals([200, []], [$response['status'], $this->getCodes($response)], $resource.', '.$property.' à '.($season ?? 'null'));
					$this->assertEquals(($property === 'seasonFirst') ? [$season, NULL] : [NULL, $season], $this->getStored($e), $resource.', '.$property.' à '.($season ?? 'null').' : la saison est écrite');

				}

			}

		}

	}

	/** Un élément créé ne porte aucune saison à laquelle comparer celle qu'il reçoit : la chercher lèverait un avertissement PHP. */
	public function testApiCreationKeepsToTheOpenSeasons(): void {

		$eZone = $this->createElements()['zone'];
		$warnings = \dev\ErrorPhpLib::countErrors();

		$bodies = [
			'zone' => ['name' => 'Parcelle postée', 'area' => 5000, 'coordinates' => NULL],
			'plot' => ['zone' => $eZone['id'], 'name' => 'Jardin posté', 'mode' => Plot::OPEN_FIELD, 'length' => NULL, 'width' => NULL, 'area' => 300, 'coordinates' => NULL]
		];

		foreach($bodies as $resource => $body) {

			foreach(self::CLOSED as $season) {

				$response = $this->callApi('POST', $resource, body: $body + ['seasonFirst' => $season]);

				$this->assertEquals([400, [ucfirst($resource).'::seasonFirst.structure']], [$response['status'], $this->getCodes($response)], $resource.' créé à '.$season);
				$this->assertEquals(0, $this->countByName($resource, $body['name']), $resource.' créé à '.$season.' : rien n\'est écrit');

			}

			$response = $this->callApi('POST', $resource, body: $body + ['seasonFirst' => self::LAST]);

			$this->assertEquals([201, self::LAST], [$response['status'], $response['body']['seasonFirst'] ?? NULL], $resource.' créé à la dernière saison ouverte');
			$this->assertEquals(1, $this->countByName($resource, $body['name']));

		}

		$this->assertEquals(0, \dev\ErrorPhpLib::countErrors() - $warnings, 'aucun avertissement PHP');

	}

	/** Un client de l'API renvoie les saisons qu'il a lues avec ce qu'il change : une fin d'avant la première saison ouverte y passe. */
	public function testStoredSeasonIsSentBack(): void {

		$season = self::FIRST - 2;

		foreach($this->createElements(seasonLast: $season) as $resource => $e) {

			if($this->assertDecorPresent($this->getStored($e) === [NULL, $season], $resource.' se termine avant les saisons ouvertes') === FALSE) {
				return;
			}

			$read = $this->callApi('GET', $resource.'/{id}', get: ['id' => $e['id']])['body'];

			$response = $this->callApi('PUT', $resource.'/{id}', body: [
				'properties' => ['name', 'seasonFirst', 'seasonLast'],
				'name' => 'Relu',
				'seasonFirst' => $read['seasonFirst'],
				'seasonLast' => $read['seasonLast']
			], get: ['id' => $e['id']]);

			$this->assertEquals([200, []], [$response['status'], $this->getCodes($response)], $resource.' : la saison lue est renvoyée');
			$this->assertEquals([NULL, $season], $this->getStored($e), $resource.' : elle ne change pas');

			$refused = [
				'seasonLast' => ['seasonLast' => $season - 1],
				'seasonFirst' => ['seasonFirst' => $season, 'seasonLast' => $season]
			];

			foreach($refused as $property => $seasons) {

				$response = $this->putSeasons($resource, $e, $seasons);

				$this->assertEquals([ucfirst($resource).'::'.$property.'.structure'], $this->getCodes($response), $resource.' : une autre saison fermée est refusée, '.$property);
				$this->assertEquals([NULL, $season], $this->getStored($e), $resource.' : rien n\'est écrit');

			}

		}

	}

	/** La dernière saison se compare à la première postée : refusée, celle-ci ne laisse pas juger l'autre sur la saison enregistrée. */
	public function testRefusedFirstSeasonIsNamedAlone(): void {

		// Sans Lib : d'autres éléments portent déjà le début refusé plus bas, qui ne vaut que pour eux
		foreach($this->createElements() as $e) {
			$e::model()->update($e, ['seasonFirst' => self::LAST]);
		}

		foreach(['bed', 'plot', 'zone'] as $resource) {

			// Un décor par élément : le début repoussé d'un jardin repousse celui de sa planche, qui retient ensuite sa fin
			$elements = $this->createElements();
			$e = $elements[$resource];

			$this->assertEquals(200, $this->putSeasons($resource, $e, ['seasonFirst' => self::LAST])['status'], $resource.' commence à la dernière saison ouverte');

			$module = ucfirst($resource);

			$response = $this->putSeasons($resource, $e, ['seasonFirst' => self::FIRST - 1, 'seasonLast' => self::FIRST]);

			$this->assertEquals([$module.'::seasonFirst.structure'], $this->getCodes($response), $resource);

			$response = $this->putSeasons($resource, $e, ['seasonFirst' => self::LAST, 'seasonLast' => self::FIRST]);

			$this->assertEquals([$module.'::seasonLast.consistency'], $this->getCodes($response), $resource.' : deux saisons ouvertes à l\'envers');

			$this->assertEquals(200, $this->putSeasons($resource, $e, ['seasonFirst' => self::FIRST, 'seasonLast' => self::FIRST])['status'], $resource.' se termine à la première');

			// Sans Lib : la fin qu'il passe à ce qu'il contient retiendrait son début avant que la sienne soit jugée
			foreach(array_diff_key($elements, [$resource => TRUE]) as $eElement) {
				$eElement::model()->update($eElement, ['seasonLast' => NULL]);
			}

			$response = $this->putSeasons($resource, $e, ['seasonFirst' => self::LAST, 'seasonLast' => self::FIRST]);

			$this->assertEquals([$module.'::seasonLast.consistency'], $this->getCodes($response), $resource.' : la fin enregistrée ne couvre pas un autre début');

		}

	}

	/** Chaque saison que propose le champ d'un formulaire est enregistrée, et la suivante est refusée. */
	public function testFormsKeepToTheSeasonsTheyOffer(): void {

		foreach(['bed', 'plot', 'zone'] as $resource) {

			// Un décor par élément : la fin qu'un jardin passe à sa planche retiendrait ensuite le début de la parcelle
			$elements = $this->createElements();
			$e = $elements[$resource];

			foreach(['seasonFirst', 'seasonLast'] as $property) {

				$input = $this->getInput($elements, $resource);

				$offered = $this->getOffered($elements, $resource, $property);

				$this->assertEquals(range(self::FIRST, self::LAST), $offered, $resource.', '.$property.' : les saisons ouvertes sont proposées');

				foreach($offered as $season) {

					$thrown = $this->post('/map/'.$resource.':doUpdate', [$property => (string)$season] + $input);

					$this->assertFalse($thrown instanceof \FailAction, $resource.', '.$property.' à '.$season.' : '.$this->describeThrown($thrown));
					$this->assertEquals(($property === 'seasonFirst') ? [$season, NULL] : [NULL, $season], $this->getStored($e), $resource.', '.$property.' à '.$season);

				}

				$stored = $this->getStored($e);

				$this->assertRefused($this->post('/map/'.$resource.':doUpdate', [$property => (string)(self::LAST + 1)] + $input), ucfirst($resource).'::'.$property.'.structure');
				$this->assertEquals($stored, $this->getStored($e), $resource.', '.$property.' : rien n\'est écrit');

			}

		}

	}

	/** Sous une parcelle ou un jardin qui commence avant les saisons ouvertes et finit après, toutes les siennes sont proposées et permises. */
	public function testSeasonsOfTheParentRemainAccepted(): void {

		$elements = $this->createElements();

		// Sans Lib, qui ramènerait les saisons du jardin à celles de la structure
		Plot::model()->update($elements['plot'], ['seasonFirst' => self::FIRST - 1, 'seasonLast' => self::LAST + 1]);

		$this->assertParentAccepted($elements, 'bed', 'jardin');

		$elements = $this->createElements(self::FIRST - 1, self::LAST + 1);

		$this->assertParentAccepted($elements, 'bed', 'parcelle');
		$this->assertParentAccepted($elements, 'plot', 'parcelle');

		$response = $this->callApi('POST', 'plot', body: ['zone' => $elements['zone']['id'], 'name' => 'Jardin posté', 'mode' => Plot::OPEN_FIELD, 'length' => NULL, 'width' => NULL, 'area' => 300, 'coordinates' => NULL, 'seasonFirst' => self::FIRST - 1]);

		$this->assertEquals([201, self::FIRST - 1], [$response['status'], $response['body']['seasonFirst'] ?? NULL], 'un jardin créé à la première saison de la parcelle');

		// Le jardin n'a pas de première saison : une saison d'avant la parcelle n'est ni ouverte ni proposée
		$this->assertEquals(200, $this->putSeasons('plot', $elements['plot'], [])['status']);
		$this->assertEquals(['Bed::seasonFirst.structure'], $this->getCodes($this->putSeasons('bed', $elements['bed'], ['seasonFirst' => self::FIRST - 2])));
		$this->assertEquals(['Plot::seasonFirst.zone'], $this->getCodes($this->putSeasons('plot', $elements['plot'], ['seasonFirst' => self::FIRST - 2])));

		// Sans Lib, comme plus haut : sous une parcelle plus large que lui, le jardin borne seul le menu de ses planches
		Plot::model()->update($elements['plot'], ['seasonFirst' => self::FIRST, 'seasonLast' => self::FIRST]);

		$this->assertEquals([self::FIRST], $this->getOffered($elements, 'bed', 'seasonFirst'), 'les saisons du jardin passent avant celles de la parcelle');

	}

	/** Une saison ouverte n'est jamais refusée comme si elle ne l'était pas : celle d'avant la parcelle, sous un jardin sans première saison. */
	public function testOpenSeasonIsNotSaidClosed(): void {

		$elements = $this->createElements(self::LAST);

		$codes = fn(int $season) => $this->getCodes($this->putSeasons('bed', $elements['bed'], ['seasonFirst' => $season]));

		$this->assertTrue(in_array('Bed::seasonFirst.structure', $codes(self::LAST + 1), TRUE), 'une saison qui n\'est pas ouverte');
		$this->assertFalse(in_array('Bed::seasonFirst.structure', $codes(self::FIRST), TRUE), 'la première saison ouverte');

	}

	/** Un jardin sous une parcelle d'une seule saison, puis une planche sous un tel jardin : hors d'elle, leur début comme leur fin sont refusés. */
	public function testSeasonsStayWithinTheParent(): void {

		$elements = $this->createElements();
		$season = self::FIRST + 1;

		foreach(['bed' => 'plot', 'plot' => 'zone'] as $resource => $parent) {

			$e = $elements[$resource];

			// Sans Lib, qui écrirait la fin du parent sur l'élément : il part sans saison
			$elements[$parent]::model()->update($elements[$parent], ['seasonFirst' => $season, 'seasonLast' => $season]);

			foreach(['seasonFirst', 'seasonLast'] as $position => $property) {

				$code = ucfirst($resource).'::'.$property.'.'.$parent;

				foreach($this->getSends($elements, $resource, $property) as $send => $callback) {

					foreach([self::FIRST, self::LAST] as $outside) {

						$label = $resource.', '.$property.' à '.$outside.', '.$send;

						$this->assertEquals([$code], $this->getCodes($callback($outside)), $label);
						$this->assertEquals([NULL, NULL], $this->getStored($e), $label.' : rien n\'est écrit');

					}

					$callback($season);

					$this->assertEquals($season, $this->getStored($e)[$position], $resource.', '.$property.' à la saison de '.$parent.', '.$send);

					// Sans Lib, pour la même raison
					$e::model()->update($e, ['seasonFirst' => NULL, 'seasonLast' => NULL]);

				}

				$this->assertTrue(AlertUi::getError($code) !== NULL, $code.' a sa phrase');

			}

			$elements[$parent]::model()->update($elements[$parent], ['seasonFirst' => NULL, 'seasonLast' => NULL]);

		}

		$this->assertTrue(str_contains(AlertUi::getError('Plot::seasonFirst.zone'), 'parcelle'), 'la phrase d\'un jardin nomme sa parcelle');
		$this->assertTrue(str_contains(AlertUi::getError('Bed::seasonFirst.plot'), 'planche'), 'la phrase d\'une planche nomme la planche');

	}

	/** Une parcelle terminée ne reçoit pas de jardin qui commence après elle. */
	public function testPlotIsNotCreatedAfterItsZone(): void {

		$elements = $this->createElements(seasonLast: self::FIRST + 1);

		$body = ['zone' => $elements['zone']['id'], 'name' => 'Jardin tardif', 'mode' => Plot::OPEN_FIELD, 'length' => NULL, 'width' => NULL, 'area' => 300, 'coordinates' => NULL, 'seasonFirst' => self::LAST];

		$response = $this->callApi('POST', 'plot', body: $body);

		$this->assertEquals([400, ['Plot::seasonFirst.zone']], [$response['status'], $this->getCodes($response)]);

		$this->assertRefused($this->post('/map/plot:doCreate', ['structure' => (string)$this->eStructure['id'], 'season' => (string)self::FIRST] + array_map(strval(...), $body)), 'Plot::seasonFirst.zone');
		$this->assertEquals(0, $this->countByName('plot', 'Jardin tardif'), 'rien n\'est écrit');

	}

	/** Les saisons d'une parcelle bornent ses jardins : finie avant le début de l'un d'eux, ou commencée après sa fin, elle le sortirait de tous les plans. */
	public function testZoneKeepsASeasonToEachPlot(): void {

		// Entre chevrons, un nom qui ne serait pas encodé perdrait sa fin dans le message de l'API
		$cases = [
			'Le jardin Serre <nord>' => ['mode' => Plot::OPEN_FIELD],
			'L\'abri Serre <nord>' => ['mode' => Plot::GREENHOUSE, 'length' => 10, 'width' => 5]
		];

		foreach($cases as $label => $values) {

			$values += ['name' => 'Serre <nord>'];

			$elements = $this->createElements();
			$ePlotLate = $this->createPlot($elements['zone'], values: $values + ['seasonFirst' => self::LAST]);

			$this->assertHeld($elements, 'zone', 'seasonLast', $ePlotLate, $label.' commence en '.self::LAST.', après la fin de la parcelle.');

			// Un jardin sans début suit celui de sa parcelle, et sa fin la retient de même
			foreach([NULL, self::FIRST] as $seasonFirst) {

				$elements = $this->createElements();
				$ePlotEarly = $this->createPlot($elements['zone'], self::FIRST, $values + ['seasonFirst' => $seasonFirst]);

				$this->assertHeld($elements, 'zone', 'seasonFirst', $ePlotEarly, $label.' finit en '.self::FIRST.', avant le début de la parcelle.');

			}

		}

	}

	/** Une planche peut avoir des saisons plus courtes que son jardin, ou n'avoir que sa parcelle : elle les retient aussi. */
	public function testParentKeepsASeasonToEachBed(): void {

		$plot = ['name' => 'Sud<2>'];

		$cases = [
			['La planche A<1>', 'de la parcelle', 'zone', fn(array $elements) => $this->getPlotFill($elements['zone'])],
			['La planche A<1> du jardin Sud<2>', 'de la parcelle', 'zone', fn(array $elements) => $this->createPlot($elements['zone'], values: $plot)],
			['La planche A<1> de l\'abri Sud<2>', 'de la parcelle', 'zone', fn(array $elements) => $this->createPlot($elements['zone'], values: $plot + ['mode' => Plot::GREENHOUSE, 'length' => 10, 'width' => 5])],
			['La planche A<1>', 'du jardin', 'plot', fn(array $elements) => $elements['plot']]
		];

		$seasons = [
			'seasonFirst' => [['seasonLast' => self::FIRST], ' finit en '.self::FIRST.', avant le début '],
			'seasonLast' => [['seasonFirst' => self::LAST], ' commence en '.self::LAST.', après la fin ']
		];

		foreach($cases as [$label, $labelParent, $parent, $getPlot]) {

			foreach($seasons as $property => [$values, $message]) {

				$elements = $this->createElements();
				$eBed = $this->createBed($getPlot($elements), $values + ['name' => 'A<1>']);

				$this->assertHeld($elements, $parent, $property, $eBed, $label.$message.$labelParent.'.');

			}

		}

	}

	/** Le refus nomme le plus tardif, dont la saison convient alors à tous, et un jardin avant une planche. */
	public function testLatestStartIsNamed(): void {

		$elements = $this->createElements();
		$eZone = $elements['zone'];

		$this->createBed($this->getPlotFill($eZone), ['name' => 'P', 'seasonFirst' => self::LAST]);

		foreach(['A' => self::FIRST, 'C' => self::FIRST + 1, 'B' => self::FIRST + 1] as $name => $season) {
			$this->createPlot($eZone, values: ['name' => $name, 'seasonFirst' => $season]);
		}

		$this->assertEquals('Le jardin B commence en '.(self::FIRST + 1).', après la fin de la parcelle.', $this->getMessage('zone', $eZone, self::FIRST));
		$this->assertEquals('La planche P commence en '.self::LAST.', après la fin de la parcelle.', $this->getMessage('zone', $eZone, self::FIRST + 1));

		$this->createPlot($eZone, values: ['name' => 'D', 'seasonFirst' => self::LAST]);

		$this->assertEquals('Le jardin D commence en '.self::LAST.', après la fin de la parcelle.', $this->getMessage('zone', $eZone, self::FIRST));
		$this->assertEquals([], $this->getCodes($this->putSeasons('zone', $eZone, ['seasonLast' => self::LAST])), 'la saison nommée convient à tous');

		foreach(['A' => self::FIRST + 1, 'C' => self::LAST, 'B' => self::LAST] as $name => $season) {
			$this->createBed($elements['plot'], ['name' => $name, 'seasonFirst' => $season]);
		}

		$this->assertEquals('La planche B commence en '.self::LAST.', après la fin du jardin.', $this->getMessage('plot', $elements['plot'], self::FIRST));

	}

	/** De même pour un début : le refus nomme celui qui finit le plus tôt, et un jardin avant une planche. */
	public function testEarliestEndIsNamed(): void {

		$elements = $this->createElements();
		$eZone = $elements['zone'];

		$this->createBed($this->getPlotFill($eZone), ['name' => 'P', 'seasonLast' => self::FIRST]);

		foreach(['A' => self::LAST, 'C' => self::FIRST + 1, 'B' => self::FIRST + 1] as $name => $season) {
			$this->createPlot($eZone, $season, ['name' => $name]);
		}

		$this->assertEquals('Le jardin B finit en '.(self::FIRST + 1).', avant le début de la parcelle.', $this->getMessage('zone', $eZone, self::LAST, 'seasonFirst'));
		$this->assertEquals('La planche P finit en '.self::FIRST.', avant le début de la parcelle.', $this->getMessage('zone', $eZone, self::FIRST + 1, 'seasonFirst'));

		$this->createPlot($eZone, self::FIRST, ['name' => 'D']);

		$this->assertEquals('Le jardin D finit en '.self::FIRST.', avant le début de la parcelle.', $this->getMessage('zone', $eZone, self::LAST, 'seasonFirst'));
		$this->assertEquals([], $this->getCodes($this->putSeasons('zone', $eZone, ['seasonFirst' => self::FIRST])), 'la saison nommée convient à tous');

		foreach(['A' => self::FIRST + 1, 'C' => self::FIRST, 'B' => self::FIRST] as $name => $season) {
			$this->createBed($elements['plot'], ['name' => $name, 'seasonLast' => $season]);
		}

		$this->assertEquals('La planche B finit en '.self::FIRST.', avant le début du jardin.', $this->getMessage('plot', $elements['plot'], self::LAST, 'seasonFirst'));

	}

	/**
	 * Un jardin terminé avec sa parcelle la suit quand elle se prolonge. Une planche finie plus tôt garde sa fin, et la parcelle ne
	 * commence plus tard qu'une fois cette planche prolongée.
	 */
	public function testZoneStartsLaterOnceItsBedIsExtended(): void {

		foreach(['API', 'formulaire'] as $send) {

			$elements = $this->createElements(self::FIRST, self::FIRST + 1);

			$put = fn(string $resource, array $seasons) => $this->getCodes(match($send) {
				'API' => $this->putSeasons($resource, $elements[$resource], $seasons),
				'formulaire' => $this->post('/map/'.$resource.':doUpdate', array_map(strval(...), $seasons) + $this->getInput($elements, $resource))
			});

			$seasons = ['seasonFirst' => self::LAST, 'seasonLast' => self::LAST];

			$this->assertEquals([], $put('bed', ['seasonLast' => self::FIRST]), $send.' : la planche finie avant son jardin');
			$this->assertEquals(['Zone::seasonFirst.plot'], $put('zone', $seasons), $send.' : le jardin finit encore avant');
			$this->assertEquals([], $put('zone', ['seasonFirst' => self::FIRST, 'seasonLast' => self::LAST]), $send.' : la parcelle prolongée');
			$this->assertEquals([[NULL, self::LAST], [NULL, self::FIRST]], [$this->getStored($elements['plot']), $this->getStored($elements['bed'])], $send.' : le jardin suit, la planche finie plus tôt garde sa fin');
			$this->assertEquals(['Zone::seasonFirst.bed'], $put('zone', $seasons), $send.' : la planche finit encore avant');
			$this->assertEquals([], $put('bed', ['seasonLast' => self::LAST]), $send.' : la planche prolongée');
			$this->assertEquals([], $put('zone', $seasons), $send.' : le début repoussé');

			$this->assertEquals([[self::LAST, self::LAST], [NULL, self::LAST], [NULL, self::LAST]], [$this->getStored($elements['zone']), $this->getStored($elements['plot']), $this->getStored($elements['bed'])], $send);

		}

	}

	/** Un jardin supprimé, une planche retirée et ce que porte une autre parcelle ou un autre jardin ne retiennent ni un début ni une fin. */
	public function testParentIgnoresWhatIsRemovedOrElsewhere(): void {

		$cases = [
			['plot', 'seasonFirst'],
			['plot', 'seasonLast'],
			['zone', 'seasonFirst'],
			['zone', 'seasonLast']
		];

		foreach($cases as [$resource, $property]) {

			// Ce qui la retiendrait, et la saison qu'elle prend
			[$held, $season, $stored] = match($property) {
				'seasonFirst' => [['seasonLast' => self::FIRST], self::LAST, [self::LAST, NULL]],
				'seasonLast' => [['seasonFirst' => self::LAST], self::FIRST, [NULL, self::FIRST]]
			};

			$elements = $this->createElements();

			$ePlotDeleted = $this->createPlot($elements['zone'], values: $held);
			PlotLib::delete($ePlotDeleted);

			$eBedDeleted = $this->createBed($elements['plot'], $held);

			// Sans Lib, qui n'en garde la ligne que si elle a été cultivée
			Bed::model()->update($eBedDeleted, ['status' => Bed::DELETED]);

			$eZoneAside = ($resource === 'zone') ? $this->createElements()['zone'] : $elements['zone'];

			$this->createBed($this->createPlot($eZoneAside), $held);
			$this->createPlot($eZoneAside, values: $held);

			foreach($this->getSends($elements, $resource, $property) as $send => $callback) {

				$this->assertEquals([], $this->getCodes($callback($season)), $resource.', '.$property.', '.$send);
				$this->assertEquals($stored, $this->getStored($elements[$resource]), $resource.', '.$property.', '.$send);

				$this->putSeasons($resource, $elements[$resource], []);

			}

		}

	}

	/** Ce qui remplit une parcelle ou un jardin porte leurs saisons : leur ancien début ne retient pas une fin qui avance avec lui, ni leur ancienne fin un début. */
	public function testBothSeasonsMoveTogether(): void {

		$fills = [
			'plot' => fn(array $elements) => Bed::model()->select(['id'])->wherePlot($elements['plot'])->wherePlotFill(TRUE)->get(),
			'zone' => fn(array $elements) => $this->getPlotFill($elements['zone'])
		];

		foreach($fills as $resource => $getFill) {

			$moves = [
				['API', ['seasonFirst' => self::LAST], ['seasonFirst' => self::FIRST, 'seasonLast' => self::FIRST + 1]],
				['formulaire', ['seasonFirst' => self::LAST], ['seasonFirst' => self::FIRST, 'seasonLast' => self::FIRST + 1]],
				['API', ['seasonLast' => self::FIRST], ['seasonFirst' => self::FIRST + 1, 'seasonLast' => self::LAST]],
				['formulaire', ['seasonLast' => self::FIRST], ['seasonFirst' => self::FIRST + 1, 'seasonLast' => self::LAST]]
			];

			foreach($moves as [$send, $before, $seasons]) {

				$elements = $this->createElements();

				$this->putSeasons($resource, $elements[$resource], $before);

				if($this->assertDecorPresent($this->getStored($getFill($elements)) === [$before['seasonFirst'] ?? NULL, $before['seasonLast'] ?? NULL], $resource.' : ce qui le remplit suit ses saisons') === FALSE) {
					return;
				}

				// Sans Lib : la planche et le jardin du décor ont reçu la fin aussi, et la garderaient
				foreach(array_diff_key($elements, [$resource => TRUE]) as $eElement) {
					$eElement::model()->update($eElement, ['seasonLast' => NULL]);
				}

				$result = match($send) {
					'API' => $this->putSeasons($resource, $elements[$resource], $seasons),
					'formulaire' => $this->post('/map/'.$resource.':doUpdate', array_map(strval(...), $seasons) + $this->getInput($elements, $resource))
				};

				$this->assertEquals([], $this->getCodes($result), $resource.', '.$send);
				$this->assertEquals([array_values($seasons), array_values($seasons)], [$this->getStored($elements[$resource]), $this->getStored($getFill($elements))], $resource.', '.$send);

			}

		}

	}

	/** Une fin enregistrée avant le début d'un jardin ou d'une planche encore sans fin se renvoie, une autre fin trop tôt est refusée. */
	public function testStoredEndBeforeAStartIsSentBack(): void {

		foreach(['plot' => 'bed', 'zone' => 'plot'] as $parent => $resource) {

			$elements = $this->createElements();

			// Sans Lib : la création borne l'élément à la fin de son parent depuis le 2026-12-20, et aucun envoi n'écrit plus cet état
			$elements[$parent]::model()->update($elements[$parent], ['seasonLast' => self::FIRST]);
			$elements[$resource]::model()->update($elements[$resource], ['seasonFirst' => self::LAST]);

			$codes = $this->getCodes($this->putSeasons($parent, $elements[$parent], ['seasonLast' => self::FIRST + 1]));

			$this->assertEquals([ucfirst($parent).'::seasonLast.'.$resource], $codes, $parent.' : une autre fin trop tôt');

			$this->assertSentBack($elements, $parent, [NULL, self::FIRST]);

			$this->assertEquals(200, $this->putSeasons($parent, $elements[$parent], [])['status'], $parent.' : une fin vide');

		}

	}

	/**
	 * Un jardin ou une planche dont les saisons sont à l'envers est déjà hors de tous les plans, où rien ne permet plus de l'ouvrir
	 * pour les corriger : une fin plus tôt que son début passe, un début plus tard que sa fin aussi, et il se renvoie tel qu'il est.
	 */
	public function testElementOutOfThePlansDoesNotHoldItsParent(): void {

		foreach(['API', 'formulaire'] as $send) {

			foreach(['plot', 'zone'] as $resource) {

				$elements = $this->createElements();
				$ePlotEnded = $this->createPlot($elements['zone'], self::LAST - 1);
				$eBed = $this->createBed($ePlotEnded);

				// Sans Lib : BedLib::acceptPlot() refuse le déplacement qui laissait à la planche une fin d'avant son début
				Bed::model()->update($eBed, ['seasonFirst' => self::LAST]);

				$elements = ['bed' => $eBed, 'plot' => $ePlotEnded, 'zone' => $elements['zone']];

				$this->assertSentBack($elements, 'bed', [self::LAST, self::LAST - 1]);

				$this->assertEquals([], $this->getCodes($this->getSends($elements, $resource, 'seasonLast')[$send](self::FIRST)), $send.', '.$resource.' : la planche déplacée');
				$this->assertEquals([NULL, self::FIRST], $this->getStored($elements[$resource]), $send.', '.$resource.' : la fin est écrite');

			}

			foreach(['bed' => 'plot', 'plot' => 'zone'] as $resource => $parent) {

				$elements = $this->createElements();

				// Sans Lib : aucun envoi n'écrit plus un jardin ou une planche à l'envers
				$elements[$resource]::model()->update($elements[$resource], ['seasonFirst' => self::LAST, 'seasonLast' => self::FIRST]);

				$this->assertEquals([], $this->getCodes($this->getSends($elements, $parent, 'seasonFirst')[$send](self::FIRST + 1)), $send.', '.$resource.' à l\'envers : le début de '.$parent);
				$this->assertEquals([self::FIRST + 1, NULL], $this->getStored($elements[$parent]), $send.', '.$resource.' : le début est écrit');

			}

			// Sans Lib, comme plus haut
			$elements = $this->createElements();

			Plot::model()->update($elements['plot'], ['seasonFirst' => self::LAST, 'seasonLast' => self::FIRST]);

			$this->assertSentBack($elements, 'plot', [self::LAST, self::FIRST]);

			$this->assertEquals([], $this->getCodes($this->getSends($elements, 'zone', 'seasonLast')[$send](self::FIRST)), $send.' : le jardin déjà fini');
			$this->assertEquals([NULL, self::FIRST], $this->getStored($elements['zone']), $send.' : la fin est écrite');

			$this->assertSentBack($elements, 'plot', [self::LAST, self::FIRST]);

		}

	}

	/**
	 * Un jardin fini avant le début enregistré de sa parcelle, avec ou sans début : les saisons lues se renvoient, une autre hors de
	 * la parcelle non. Il ne retient pas un autre début de la parcelle, qui ne lui retire rien. De même pour une planche et son jardin.
	 */
	public function testStoredSeasonsOutsideTheParentAreSentBack(): void {

		foreach(['bed' => 'plot', 'plot' => 'zone'] as $resource => $parent) {

			foreach([[NULL, self::FIRST], [self::LAST, self::FIRST]] as $stored) {

				$elements = $this->createElements();
				$e = $elements[$resource];

				// Sans Lib : un début repoussé après la fin d'un jardin ou d'une planche est refusé
				$elements[$parent]::model()->update($elements[$parent], ['seasonFirst' => self::LAST]);
				$e::model()->update($e, ['seasonFirst' => $stored[0], 'seasonLast' => $stored[1]]);

				$this->assertSentBack($elements, $resource, $stored);
				$this->assertSentBack($elements, $parent, [self::LAST, NULL]);

				$codes = $this->getCodes($this->putSeasons($resource, $e, ['seasonLast' => self::FIRST + 1]));

				$this->assertEquals([ucfirst($resource).'::seasonLast.'.$parent], $codes, $resource.' '.json_encode($stored).' : une autre fin hors de '.$parent);

				foreach($this->getSends($elements, $parent, 'seasonFirst') as $send => $callback) {

					$this->assertEquals([], $this->getCodes($callback(self::FIRST + 1)), $parent.', '.$send.' : un autre début, '.$resource.' déjà fini '.json_encode($stored));
					$this->assertEquals([self::FIRST + 1, NULL], $this->getStored($elements[$parent]), $parent.', '.$send.' : il est écrit');

					// Sans Lib, comme plus haut : la porte suivante repart du même début
					$elements[$parent]::model()->update($elements[$parent], ['seasonFirst' => self::LAST]);

				}

			}

		}

	}

	/** Une planche déplacée dans le même envoi suit les saisons de son nouveau jardin, même pour la saison qu'elle portait déjà. */
	public function testMovedBedFollowsItsNewPlot(): void {

		$elements = $this->createElements();
		$eBed = $elements['bed'];

		$ePlotEnded = $this->createPlot($elements['zone'], self::FIRST);
		$ePlotStarted = $this->createPlot($elements['zone']);
		$ePlotOpen = $this->createPlot($elements['zone']);

		Plot::model()->update($ePlotStarted, ['seasonFirst' => self::LAST]);

		$sends = [
			'API' => fn(Plot $ePlot, array $seasons) => $this->callApi('PUT', 'bed/{id}', body: ['properties' => ['plot', 'seasonFirst', 'seasonLast'], 'plot' => $ePlot['id'], 'seasonFirst' => $seasons[0], 'seasonLast' => $seasons[1]], get: ['id' => $eBed['id']]),
			'formulaire' => fn(Plot $ePlot, array $seasons) => $this->post('/map/bed:doUpdate', ['plot' => (string)$ePlot['id'], 'seasonFirst' => (string)$seasons[0], 'seasonLast' => (string)$seasons[1]] + $this->getInput($elements, 'bed'))
		];

		// Les saisons enregistrées sont celles que l'envoi garde
		$refused = [
			'un début après la fin du nouveau jardin' => [$ePlotEnded, [self::LAST, NULL], 'Bed::seasonFirst.plot'],
			'une fin avant son début' => [$ePlotStarted, [NULL, self::FIRST], 'Bed::seasonLast.plot'],
			'deux saisons à l\'envers, dans un jardin sans saison' => [$ePlotOpen, [self::LAST, self::FIRST], 'Bed::seasonLast.consistency']
		];

		foreach($sends as $send => $callback) {

			foreach($refused as $case => [$ePlot, $seasons, $code]) {

				// Sans Lib : aucun envoi n'écrit deux saisons à l'envers
				Bed::model()->update($eBed, ['seasonFirst' => $seasons[0], 'seasonLast' => $seasons[1]]);

				$this->assertEquals([$code], $this->getCodes($callback($ePlot, $seasons)), $send.', '.$case);
				$this->assertEquals([$elements['plot']['id'], $seasons], [$this->getPlotId($eBed), $this->getStored($eBed)], $send.', '.$case.' : rien n\'est écrit');

			}

			$result = $callback($ePlotEnded, [self::FIRST, NULL]);

			$this->assertEquals([$ePlotEnded['id'], [self::FIRST, self::FIRST]], [$this->getPlotId($eBed), $this->getStored($eBed)], $send.' : '.json_encode($this->getCodes($result)));

			// Sans Lib : la planche repart du premier jardin pour l'envoi suivant
			Bed::model()->update($eBed, ['plot' => $elements['plot']]);

		}

	}

	/**
	 * Une planche déplacée sans ses saisons garde au moins une saison dans son nouveau jardin, dont elle prend les bornes. Finie avant
	 * qu'il commence ou commencée après sa fin, elle est refusée, et une saison vide ne la retient pas.
	 */
	public function testMovedBedKeepsASeason(): void {

		$elements = $this->createElements();
		$eBed = $this->createBed($elements['plot'], ['name' => 'A<1>']);

		$ePlotStarted = $this->createPlot($elements['zone'], values: ['seasonFirst' => self::LAST]);
		$ePlotEnded = $this->createPlot($elements['zone'], self::FIRST);
		$ePlotShort = $this->createPlot($elements['zone'], self::FIRST + 1, ['seasonFirst' => self::FIRST + 1]);
		$ePlotOpen = $this->createPlot($elements['zone']);

		$ended = fn(int $season) => 'La planche A<1> finit en '.$season.', avant le début de ce jardin.';
		$started = fn(int $season) => 'La planche A<1> commence en '.$season.', après la fin de ce jardin.';

		$refused = [
			'finie avant le jardin' => [$ePlotStarted, [self::FIRST, self::FIRST], 'Bed::plot.seasonFirst', $ended(self::FIRST)],
			'sans début, finie la saison d\'avant' => [$ePlotStarted, [NULL, self::LAST - 1], 'Bed::plot.seasonFirst', $ended(self::LAST - 1)],
			'commencée après le jardin' => [$ePlotEnded, [self::LAST, self::LAST], 'Bed::plot.seasonLast', $started(self::LAST)],
			'sans fin, commencée la saison d\'après' => [$ePlotEnded, [self::FIRST + 1, NULL], 'Bed::plot.seasonLast', $started(self::FIRST + 1)],
			'finie avant un jardin d\'une saison' => [$ePlotShort, [NULL, self::FIRST], 'Bed::plot.seasonFirst', $ended(self::FIRST)],
			'commencée après lui' => [$ePlotShort, [self::LAST, NULL], 'Bed::plot.seasonLast', $started(self::LAST)]
		];

		$accepted = [
			'finie quand le jardin commence' => [$ePlotStarted, [self::FIRST, self::LAST], [self::LAST, self::LAST]],
			'commencée quand il finit' => [$ePlotEnded, [self::FIRST, NULL], [self::FIRST, self::FIRST]],
			'plus longue que lui' => [$ePlotShort, [self::FIRST, self::LAST], [self::FIRST + 1, self::FIRST + 1]],
			'sans saison' => [$ePlotEnded, [NULL, NULL], [NULL, self::FIRST]],
			'dans un jardin sans saison' => [$ePlotOpen, [self::FIRST, self::FIRST], [self::FIRST, self::FIRST]],
			// Déjà hors de tous les plans : le déplacement ne lui retire rien
			'à l\'envers' => [$ePlotStarted, [self::LAST, self::FIRST], [self::LAST, self::FIRST]]
		];

		foreach(['API', 'formulaire'] as $send) {

			foreach($refused as $case => [$ePlot, $seasons, $code, $message]) {

				$this->putBack($eBed, $elements['plot'], $seasons);

				$result = $this->move($send, $elements['plot'], $ePlot, [$eBed]);

				if($this->assertEquals([$code], $this->getCodes($result), $send.', '.$case) === FALSE) {
					continue;
				}

				$this->assertEquals([$elements['plot']['id'], $seasons], [$this->getPlotId($eBed), $this->getStored($eBed)], $send.', '.$case.' : rien n\'est écrit');

				match($send) {
					'API' => $this->assertEquals([$message], array_column($result['body'], 'message'), $send.', '.$case),
					'formulaire' => $this->assertEquals(['plot'], array_column($result->getFailWatch()->get(), 3), $send.', '.$case.' : le refus se lit sous le jardin')
				};

			}

			foreach($accepted as $case => [$ePlot, $seasons, $stored]) {

				$this->putBack($eBed, $elements['plot'], $seasons);

				$result = $this->move($send, $elements['plot'], $ePlot, [$eBed]);

				$this->assertEquals([$ePlot['id'], $stored], [$this->getPlotId($eBed), $this->getStored($eBed)], $send.', '.$case.' : '.json_encode($this->getCodes($result)));

			}

		}

	}

	/** Une planche déjà hors de son jardin s'y renvoie, et se ramène dans un jardin de ses saisons. */
	public function testBedOutsideItsPlotIsMovedBack(): void {

		$elements = $this->createElements();

		$ePlotStarted = $this->createPlot($elements['zone'], values: ['seasonFirst' => self::LAST]);
		$ePlotShort = $this->createPlot($elements['zone'], self::FIRST, ['seasonFirst' => self::FIRST]);
		$eBed = $this->createBed($ePlotStarted);

		foreach(['API', 'formulaire'] as $send) {

			$this->putBack($eBed, $ePlotStarted, [NULL, self::FIRST]);

			$result = $this->move($send, $ePlotStarted, $ePlotStarted, [$eBed]);

			match($send) {
				'API' => $this->assertEquals(200, $result['status'], $send.' : '.json_encode($this->getCodes($result))),
				'formulaire' => $this->assertTrue($result instanceof \ViewAction, $send.' : '.$this->describeThrown($result))
			};

			$this->assertEquals([$ePlotStarted['id'], [NULL, self::FIRST]], [$this->getPlotId($eBed), $this->getStored($eBed)], $send.' : le même jardin');

			$result = $this->move($send, $ePlotStarted, $ePlotShort, [$eBed]);

			$this->assertEquals([$ePlotShort['id'], [NULL, self::FIRST]], [$this->getPlotId($eBed), $this->getStored($eBed)], $send.' : '.json_encode($this->getCodes($result)));

		}

	}

	/** Plusieurs planches déplacées ensemble : une seule refusée les retient toutes, et le refus nomme celle qui finit le plus tôt. */
	public function testMovedBedsAreHeldTogether(): void {

		$elements = $this->createElements();
		$ePlotStarted = $this->createPlot($elements['zone'], values: ['seasonFirst' => self::LAST]);

		$beds = [
			$elements['bed'],
			$this->createBed($elements['plot'], ['seasonLast' => self::FIRST + 1]),
			$this->createBed($elements['plot'], ['seasonLast' => self::FIRST])
		];

		$getStored = fn() => array_map(fn(Bed $eBed) => [$this->getPlotId($eBed), $this->getStored($eBed)], $beds);
		$before = $getStored();

		$thrown = $this->move('formulaire', $elements['plot'], $ePlotStarted, $beds);

		if($this->assertEquals(['Bed::plot.seasonFirst'], $this->getCodes($thrown), $this->describeThrown($thrown)) === FALSE) {
			return;
		}

		$this->assertEquals($beds[2]['name'], $thrown->getFailWatch()->get()[0][2]['eBed']['name']);
		$this->assertEquals($before, $getStored(), 'aucune ne change de jardin');

		// Sans Lib : la fin de chacune convient au nouveau jardin
		Bed::model()->whereId('IN', new \Collection($beds))->update(['seasonLast' => self::LAST]);

		$thrown = $this->move('formulaire', $elements['plot'], $ePlotStarted, $beds);

		$this->assertEquals(array_fill(0, 3, [$ePlotStarted['id'], [NULL, self::LAST]]), $getStored(), $this->describeThrown($thrown));

	}

	/** Une planche envoyée avec son nouveau jardin et des saisons qu'il porte n'est pas jugée sur les siennes. */
	public function testMovedBedTakesTheSeasonsSentWithItsPlot(): void {

		$elements = $this->createElements();
		$eBed = $elements['bed'];

		$ePlotStarted = $this->createPlot($elements['zone'], values: ['seasonFirst' => self::LAST]);

		$sends = [
			'API' => fn() => $this->callApi('PUT', 'bed/{id}', body: ['properties' => ['plot', 'seasonFirst', 'seasonLast'], 'plot' => $ePlotStarted['id'], 'seasonFirst' => self::LAST, 'seasonLast' => NULL], get: ['id' => $eBed['id']]),
			'formulaire' => fn() => $this->post('/map/bed:doUpdate', ['plot' => (string)$ePlotStarted['id'], 'seasonFirst' => (string)self::LAST] + $this->getInput($elements, 'bed'))
		];

		foreach($sends as $send => $callback) {

			$this->putBack($eBed, $elements['plot'], [self::FIRST, self::FIRST]);

			$result = $callback();

			$this->assertEquals([$ePlotStarted['id'], [self::LAST, NULL]], [$this->getPlotId($eBed), $this->getStored($eBed)], $send.' : '.json_encode($this->getCodes($result)));

		}

	}

	/** Le menu garde la saison enregistrée que le formulaire ne propose plus : renommer ne change alors que le nom. */
	public function testRenameKeepsTheStoredSeasons(): void {

		$elements = $this->createElements();

		// « Modifier des planches » n'a pas de saison enregistrée : son menu part vide
		$eBedCollection = new Bed([
			'plot' => PlotLib::getById($elements['plot']['id']),
			'zone' => ZoneLib::getById($elements['zone']['id']),
			'structure' => $this->eStructure
		]);

		foreach(['seasonFirst', 'seasonLast'] as $property) {
			$this->assertEquals([range(self::FIRST, self::LAST), ''], $this->getMenu($eBedCollection, $property), 'plusieurs planches, '.$property);
		}

		$cases = [
			[NULL, self::FIRST - 2],
			[self::FIRST - 2, NULL],
			[self::FIRST - 3, self::FIRST - 2],
			[self::LAST + 1, NULL],
			[self::FIRST, self::LAST]
		];

		foreach($elements as $resource => $e) {

			foreach($cases as $case) {

				// Sans Lib : ce que laisse une structure qui a retiré depuis sa première ou sa dernière saison
				$e::model()->update($e, ['seasonFirst' => $case[0], 'seasonLast' => $case[1]]);

				$this->assertRenamed($elements, $resource, $resource.' '.json_encode($case));

			}

			$e::model()->update($e, ['seasonFirst' => NULL, 'seasonLast' => NULL]);

		}

	}

	public function testCreationFormsKeepToTheOpenSeasons(): void {

		$eZone = $this->createElements()['zone'];

		$input = [
			'structure' => (string)$this->eStructure['id'],
			'season' => (string)self::LAST,
			'area' => '500',
			'coordinates' => ''
		];

		$inputs = [
			'zone' => ['name' => 'Parcelle saisie'] + $input,
			'plot' => ['name' => 'Jardin saisi', 'zone' => (string)$eZone['id'], 'mode' => Plot::OPEN_FIELD, 'length' => '', 'width' => ''] + $input
		];

		foreach($inputs as $resource => $input) {

			$this->assertRefused($this->post('/map/'.$resource.':doCreate', $input + ['seasonFirst' => (string)(self::LAST + 1)]), ucfirst($resource).'::seasonFirst.structure');
			$this->assertEquals(0, $this->countByName($resource, $input['name']), $resource.' : rien n\'est écrit');

			$thrown = $this->post('/map/'.$resource.':doCreate', $input + ['seasonFirst' => (string)self::LAST]);

			$this->assertEquals(1, $this->countByName($resource, $input['name']), $resource.' : '.$this->describeThrown($thrown));

		}

	}

	/** « Modifier des planches » construit une planche qui n'est pas en base : la règle lit la structure du jardin. */
	public function testBedsKeepToTheOpenSeasonsTogether(): void {

		$elements = $this->createElements();

		$eBed = $elements['bed'];
		$eBedOther = $this->createBed($elements['plot']);
		$eBedAside = $this->createBed($elements['plot']);

		$input = $this->getInputCollection($elements['plot'], [$eBed, $eBedOther]);

		$refused = [
			'Bed::seasonFirst.structure' => ['seasonFirst' => (string)(self::FIRST - 1), 'seasonLast' => (string)self::LAST],
			'Bed::seasonLast.structure' => ['seasonFirst' => (string)self::FIRST, 'seasonLast' => (string)(self::LAST + 1)]
		];

		foreach($refused as $code => $seasons) {

			$this->assertRefused($this->post('/map/bed:doUpdateSeasonCollection', $seasons + $input), $code);
			$this->assertEquals([[NULL, NULL], [NULL, NULL]], [$this->getStored($eBed), $this->getStored($eBedOther)], $code.' : rien n\'est écrit');

		}

		$thrown = $this->post('/map/bed:doUpdateSeasonCollection', ['seasonFirst' => (string)self::FIRST, 'seasonLast' => (string)self::LAST] + $input);

		$this->assertFalse($thrown instanceof \FailAction, $this->describeThrown($thrown));
		$this->assertEquals([[self::FIRST, self::LAST], [self::FIRST, self::LAST]], [$this->getStored($eBed), $this->getStored($eBedOther)], 'les deux planches cochées prennent les saisons');
		$this->assertEquals([NULL, NULL], $this->getStored($eBedAside), 'la troisième garde les siennes');

	}

	/**
	 * Une planche, son jardin et sa parcelle, dans l'ordre où un cas les modifie : la fin écrite sur une parcelle passe à son jardin
	 * et à sa planche, qui auraient alors changé avant leur tour (SeasonLib::bound()).
	 */
	private function createElements(?int $seasonFirst = NULL, ?int $seasonLast = NULL): array {

		$eZone = new Zone([
			'name' => 'Parcelle des saisons ouvertes',
			'structure' => $this->eStructure,
			'area' => 10000,
			'coordinates' => NULL,
			'seasonFirst' => $seasonFirst,
			'seasonLast' => $seasonLast
		]);

		// Sans build(), qui refuserait les saisons retirées depuis par la structure, celles que des cas éprouvent
		ZoneLib::create($eZone);

		$ePlot = $this->createPlot($eZone);

		return ['bed' => $this->createBed($ePlot), 'plot' => $ePlot, 'zone' => $eZone];

	}

	private function createPlot(Zone $eZone, ?int $seasonLast = NULL, array $values = []): Plot {

		$ePlot = new Plot($values + [
			'name' => 's'.uniqid(),
			'zone' => $eZone,
			'mode' => Plot::OPEN_FIELD,
			'area' => 100,
			'coordinates' => NULL,
			'seasonFirst' => NULL,
			'seasonLast' => $seasonLast
		]);

		// Sans build(), qui jugerait le nom et la surface : le cas ne lit que les saisons
		PlotLib::create($ePlot);

		return $ePlot;

	}

	private function createBed(Plot $ePlot, array $values = []): Bed {

		$eBed = new Bed($values + [
			'name' => 's'.uniqid(),
			'plot' => $ePlot,
			'zoneFill' => FALSE,
			'plotFill' => FALSE,
			'length' => 20,
			'width' => 80,
			'alleyWidth' => NULL,
			'seasonFirst' => NULL,
			'seasonLast' => NULL
		]);

		// Sans build(), qui jugerait les dimensions : le cas ne lit que les saisons
		BedLib::create($eBed);

		return $eBed;

	}

	/** Le jardin qui porte les planches posées à même la parcelle, créé avec elle. */
	private function getPlotFill(Zone $eZone): Plot {

		return Plot::model()
			->select(Plot::getSelection())
			->whereZone($eZone)
			->whereZoneFill(TRUE)
			->get();

	}

	/** Ce que poste le panneau de modification, sans saison. */
	private function getInput(array $elements, string $resource): array {

		return [
			'structure' => (string)$this->eStructure['id'],
			'id' => (string)$elements[$resource]['id'],
			'season' => (string)self::LAST,
			'seasonFirst' => '',
			'seasonLast' => ''
		] + match($resource) {
			'zone' => ['name' => 'Parcelle modifiée', 'area' => '10000'],
			'plot' => ['name' => 'Jardin modifié', 'area' => '100', 'length' => '', 'width' => '', 'coordinates' => ''],
			'bed' => ['plot' => (string)$elements['plot']['id'], 'name' => 'Modifiée', 'length' => '20', 'width' => '80', 'alleyWidth' => '']
		};

	}

	/** Ce que poste « Modifier des planches » depuis le plan, sans saison. */
	private function getInputCollection(Plot $ePlot, array $beds): array {

		return [
			'structure' => (string)$this->eStructure['id'],
			'plot' => (string)$ePlot['id'],
			'season' => (string)self::LAST,
			'origin' => PlanUi::VIEW_PLAN,
			'ids' => array_map(fn(Bed $eBed) => (string)$eBed['id'], $beds),
			'seasonFirst' => '',
			'seasonLast' => ''
		];

	}

	/** Les saisons vont ensemble dans une modification : celle qui n'est pas donnée part à null. */
	private function putSeasons(string $resource, \Element $e, array $seasons): array {

		return $this->callApi('PUT', $resource.'/{id}', body: [
			'properties' => ['seasonFirst', 'seasonLast']
		] + $seasons + ['seasonFirst' => NULL, 'seasonLast' => NULL], get: ['id' => $e['id']]);

	}

	/** Les refus d'une réponse de l'API, ou de ce que lève la page d'un formulaire. */
	private function getCodes(array|\Throwable $result): array {

		if($result instanceof \Throwable) {
			return ($result instanceof \FailAction) ? array_column($result->getFailWatch()->get(), 1) : [];
		}

		return ($result['status'] < 400) ? [] : array_column($result['body'], 'code');

	}

	/** Ce que lit un client de l'API dont une saison est refusée. */
	private function getMessage(string $resource, \Element $e, int $season, string $property = 'seasonLast'): string {
		return implode(' ', array_column($this->putSeasons($resource, $e, [$property => $season])['body'], 'message'));
	}

	/** Une saison envoyée par chaque porte qui l'écrit, l'autre partant vide. */
	private function getSends(array $elements, string $resource, string $property): array {

		$sends = [
			'API' => fn(int $season) => $this->putSeasons($resource, $elements[$resource], [$property => $season]),
			'formulaire' => fn(int $season) => $this->post('/map/'.$resource.':doUpdate', [$property => (string)$season] + $this->getInput($elements, $resource))
		];

		if($resource === 'bed') {
			$sends[self::SEVERAL] = fn(int $season) => $this->post('/map/bed:doUpdateSeasonCollection', [$property => (string)$season] + $this->getInputCollection($elements['plot'], [$elements['bed']]));
		}

		return $sends;

	}

	private function getStored(\Element $e): array {

		$eElementStored = $e::model()
			->select(['seasonFirst', 'seasonLast'])
			->whereId($e['id'])
			->get();

		return [$eElementStored['seasonFirst'], $eElementStored['seasonLast']];

	}

	private function getPlotId(Bed $eBed): int {
		return Bed::model()->select('plot')->whereId($eBed['id'])->get()['plot']['id'];
	}

	/** Sans Lib : la planche repart de ce jardin et de ces saisons, que ses bornes refuseraient. */
	private function putBack(Bed $eBed, Plot $ePlot, array $seasons): void {
		Bed::model()->update($eBed, ['plot' => $ePlot, 'zone' => $ePlot['zone'], 'seasonFirst' => $seasons[0], 'seasonLast' => $seasons[1]]);
	}

	/** Un déplacement sans saison, par l'API pour une planche, ou par « Déplacer » depuis le plan pour celles qui sont cochées. */
	private function move(string $send, Plot $ePlotOrigin, Plot $ePlot, array $beds): array|\Throwable {

		return match($send) {
			'API' => $this->callApi('PUT', 'bed/{id}', body: ['properties' => ['plot'], 'plot' => $ePlot['id']], get: ['id' => $beds[0]['id']]),
			'formulaire' => $this->post('/map/bed:doUpdatePlotCollection', [
				'structure' => (string)$this->eStructure['id'],
				'plotOrigin' => (string)$ePlotOrigin['id'],
				'season' => (string)self::LAST,
				'plot' => (string)$ePlot['id'],
				'ids' => array_map(fn(Bed $eBed) => (string)$eBed['id'], $beds)
			])
		};

	}

	private function countByName(string $resource, string $name): int {

		$m = match($resource) {
			'zone' => Zone::model(),
			'plot' => Plot::model()
		};

		return $m
			->whereStructure($this->eStructure)
			->whereName($name)
			->count();

	}

	/** Les saisons que propose le menu d'un élément, relu avec son jardin et sa parcelle. */
	private function getOffered(array $elements, string $resource, string $property): array {

		$id = $elements[$resource]['id'];

		return $this->getMenu(match($resource) {
			'zone' => ZoneLib::getById($id),
			'plot' => PlotLib::getById($id),
			'bed' => BedLib::getById($id)
		}, $property)[0];

	}

	/** Les saisons d'un menu et celle que le navigateur posterait : l'option choisie, sinon la première. */
	private function getMenu(\Element $e, string $property): array {

		$field = new \util\FormUi()->dynamicField($e, $property);

		preg_match_all('/<option value="([0-9]*)"([^>]*)>/', $field, $matches, PREG_SET_ORDER);

		$selected = array_values(array_filter($matches, fn(array $match) => str_contains($match[2], 'selected')));

		return [
			array_map(intval(...), array_values(array_filter(array_column($matches, 1), fn(string $value) => $value !== ''))),
			($selected[0] ?? $matches[0])[1]
		];

	}

	/** Un appel de l'API laisse le compte en ligne posé par un jeton : le formulaire se poste sous le même compte, connecté comme à l'écran. */
	private function post(string $path, array $input): \Throwable {

		\user\ConnectionLib::setOnline($this->getAdmin(), byToken: FALSE);

		return $this->replayPost($path, $input);

	}

	/** Les saisons d'un élément qui en contient un autre, d'une avant les saisons ouvertes à une après, par toutes les portes qui les écrivent. */
	private function assertParentAccepted(array $elements, string $resource, string $parent): void {

		$e = $elements[$resource];

		foreach(['seasonFirst', 'seasonLast'] as $position => $property) {

			$offered = $this->getOffered($elements, $resource, $property);

			$this->assertEquals(range(self::FIRST - 1, self::LAST + 1), $offered, $resource.', '.$property.' : les saisons de '.$parent.' sont proposées');

			foreach($this->getSends($elements, $resource, $property) as $send => $callback) {

				foreach($offered as $season) {

					$result = $callback($season);

					$this->assertEquals($season, $this->getStored($e)[$position], $resource.', '.$parent.', '.$property.' à '.$season.', '.$send.' : '.json_encode($this->getCodes($result)));

				}

			}

		}

	}

	/**
	 * Un début posté après la fin de `$eElementHeld`, qui finit à la première saison ouverte, ou une fin avant son début, qu'il a à la
	 * dernière, sont refusés par chaque porte sans rien écrire. La saison où il finit ou commence est acceptée.
	 */
	private function assertHeld(array $elements, string $resource, string $property, Plot|Bed $eElementHeld, string $message): void {

		$e = $elements[$resource];
		$code = ucfirst($resource).'::'.$property.'.'.(($eElementHeld instanceof Plot) ? 'plot' : 'bed');

		[$refused, $accepted, $stored] = match($property) {
			'seasonFirst' => [[self::FIRST + 1, self::LAST], self::FIRST, [self::FIRST, NULL]],
			'seasonLast' => [[self::LAST - 1, self::FIRST], self::LAST, [NULL, self::LAST]]
		};

		foreach($this->getSends($elements, $resource, $property) as $send => $callback) {

			$label = $message.' '.$send;
			$before = [$this->getStored($e), $this->getStored($eElementHeld)];

			foreach($refused as $season) {

				$this->assertEquals([$code], $this->getCodes($callback($season)), $label.', '.$season);
				$this->assertEquals($before, [$this->getStored($e), $this->getStored($eElementHeld)], $label.', '.$season.' : rien n\'est écrit');

			}

			// Une fin passe à ce qui n'en a pas, un début laisse le sien vide à ce qui n'en a pas
			$storedHeld = match($property) {
				'seasonFirst' => $before[1],
				'seasonLast' => [self::LAST, self::LAST]
			};

			$this->assertEquals([], $this->getCodes($callback($accepted)), $label.' : la saison nommée');
			$this->assertEquals([$stored, $storedHeld], [$this->getStored($e), $this->getStored($eElementHeld)], $label.' : la saison nommée est écrite');

			$this->assertEquals(200, $this->putSeasons($resource, $e, [])['status'], $label.' : une saison vide');

		}

		$this->assertEquals($message, $this->getMessage($resource, $e, end($refused), $property));

	}

	/** Un élément qui porte ces saisons se renomme par l'API avec ce qu'elle en a rendu, puis par le panneau. */
	private function assertSentBack(array $elements, string $resource, array $stored): void {

		$e = $elements[$resource];
		$label = $resource.' '.json_encode($stored);

		if($this->assertDecorPresent($this->getStored($e) === $stored, $label) === FALSE) {
			return;
		}

		$read = $this->callApi('GET', $resource.'/{id}', get: ['id' => $e['id']])['body'];
		$properties = ($resource === 'bed') ? ['plot', 'name', 'seasonFirst', 'seasonLast'] : ['name', 'seasonFirst', 'seasonLast'];

		$response = $this->callApi('PUT', $resource.'/{id}', body: ['properties' => $properties, 'name' => 'Relu'] + array_intersect_key($read, array_flip($properties)), get: ['id' => $e['id']]);

		$this->assertEquals([200, []], [$response['status'], $this->getCodes($response)], $label.' : les saisons lues sont renvoyées');
		$this->assertEquals($stored, $this->getStored($e), $label.' : elles ne changent pas');

		$this->assertRenamed($elements, $resource, $label);

	}

	/** Un renommage par le panneau, qui poste les saisons telles que ses deux menus les portent. */
	private function assertRenamed(array $elements, string $resource, string $label): void {

		$m = $elements[$resource]::model();
		$id = $elements[$resource]['id'];

		$e = match($resource) {
			'zone' => ZoneLib::getById($id),
			'plot' => PlotLib::getById($id),
			'bed' => BedLib::getById($id)
		};

		$stored = $this->getStored($e);
		$input = ['name' => 'r'.uniqid()] + $this->getInput($elements, $resource);

		foreach(['seasonFirst', 'seasonLast'] as $position => $property) {

			[$seasons, $selected] = $this->getMenu($e, $property);

			$sorted = $seasons;
			sort($sorted);

			$this->assertEquals([(string)$stored[$position], $sorted], [$selected, $seasons], $label.', '.$property.' : la saison enregistrée est choisie, à sa place au menu');

			$input[$property] = $selected;

		}

		$result = $this->post('/map/'.$resource.':doUpdate', $input);

		$this->assertEquals([], $this->getCodes($result), $label.' : le renommage passe');
		$this->assertEquals($stored, $this->getStored($e), $label.' : les saisons ne changent pas');
		$this->assertEquals($input['name'], $m->select('name')->whereId($id)->get()['name'], $label.' : le nom change');

	}

	private function assertRefused(\Throwable $thrown, string $code): void {
		$this->assertEquals([$code], $this->getCodes($thrown), $this->describeThrown($thrown));
	}

}
?>
