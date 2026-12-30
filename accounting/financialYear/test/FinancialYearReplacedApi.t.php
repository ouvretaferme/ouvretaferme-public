<?php
namespace financialYear;

require_once(LIME_DIRECTORY.'/base/structure/test/PageReplayFixture.php');

/**
 * `POST` et `PUT financialYear` remplaçaient derrière un 201 ou un 200 la tenue, le type de comptabilité et le plan que le
 * régime impose : chacun est maintenant refusé sous le nom de son champ. La valeur imposée passe, et un exercice relu se
 * renvoie tel quel.
 *
 * Les créations se font en 1900, hors de tout exercice de la structure F1 du décor, et le `PUT` joue sur 2027, ouvert et
 * sans écriture. Lancement : dev/test package=financialYear file=FinancialYearReplacedApi
 */
class FinancialYearReplacedApiTest extends \account\AccountingApiTest {

	use \structure\PageReplayFixture;

	const PROPERTIES = ['taxSystem', 'incomeTax', 'accountingMode', 'accountingType', 'plan'];

	/** Le micro-BA au livre des recettes, que chaque cas complète. */
	const BODY = [
		'taxSystem' => FinancialYear::MICRO_BA,
		'incomeTax' => NULL,
		'startDate' => '1900-01-01',
		'endDate' => '1900-12-31',
		'legalCategory' => \structure\StructureSetting::CATEGORIE_JURIDIQUE_ENTREPRENEUR_INDIVIDUEL,
		'gaecFormat' => NULL,
		'associates' => NULL,
		'accountingMode' => FinancialYear::CASH_RECEIPTS,
		'accountingType' => FinancialYear::CASH,
		'plan' => FinancialYear::AGRICULTURAL,
	];

	/** `getOpenFinancialYears()` est mémoïsé par structure, hors de la transaction que le cas annule. */
	public function tearDown(): void {

		parent::tearDown();

		FinancialYearLib::deleteCache($this->eStructure);
		\structure\ConfigurationLib::forget($this->eStructure);

	}

	/** Une création de plus : le décor tient deux exercices ouverts, le plafond que la création refuse de dépasser. */
	private function releaseOpenFinancialYear(): void {

		// create() verrouille la structure puis tous ses exercices : le décor suit le même ordre, sans quoi il croise un autre test
		\structure\Structure::model()->select('id')->whereId($this->eStructure)->option('for-update')->get();
		FinancialYear::model()->select('id')->option('for-update')->getCollection();

		// Sans build(), qui ne construit pas status : le cas ne veut que libérer une place d'exercice ouvert, sans clôture
		FinancialYear::model()->update(FinancialYearLib::getLastOpen(), ['status' => FinancialYear::CLOSE]);

		FinancialYearLib::deleteCache($this->eStructure);

	}

	/** L'exercice créé par ce corps, relu en base puis retiré pour laisser sa période au cas suivant. */
	private function assertCreated(array $values, string $label): void {

		$response = $this->callApi('POST', 'financialYear', $values + self::BODY);

		$this->assertEquals(201, $response['status'], $label.' : '.json_encode($response['body']));

		if($response['status'] !== 201) {
			return;
		}

		$eFinancialYear = new FinancialYear(['id' => $response['body']['id']]);

		$this->assertEquals(array_intersect_key(array_replace(self::BODY, $values), array_flip(self::PROPERTIES)), $this->read($eFinancialYear), $label.', écrit comme envoyé');

		FinancialYear::model()->delete($eFinancialYear);
		FinancialYearLib::deleteCache($this->eStructure);

	}

	private function put(FinancialYear $eFinancialYear, array $values): array {
		return $this->callApi('PUT', 'financialYear/{id}', ['properties' => array_keys($values)] + $values, ['id' => $eFinancialYear['id']]);
	}

	/** Le corps entier que rend `GET`, renvoyé tel quel avec `$more`. */
	private function putRead(FinancialYear $eFinancialYear, array $more = []): array {

		$get = ['id' => $eFinancialYear['id']];

		return $this->callApi('PUT', 'financialYear/{id}', $more + $this->callApi('GET', 'financialYear/{id}', get: $get)['body'], $get);

	}

	private function read(FinancialYear $eFinancialYear): array {

		return FinancialYear::model()
			->select(self::PROPERTIES)
			->whereId($eFinancialYear)
			->get()
			->extracts(self::PROPERTIES);

	}

	/** L'exercice 2027 dans l'état de départ du cas. Sans `build()` : c'est l'état que la route doit ensuite faire évoluer. */
	private function setFinancialYear(array $values): FinancialYear {

		$eFinancialYear = $this->financialYearByYear('2027');

		FinancialYear::model()->update($eFinancialYear, $values);
		FinancialYearLib::deleteCache($this->eStructure);

		return $eFinancialYear;

	}

	private function assertUnavailable(string $property, string $message, array $response, string $label): void {

		$this->assertEquals([400, ['FinancialYear::'.$property.'.unavailable']], [$response['status'], array_column($response['body'], 'code')], $label.' : '.json_encode($response['body']));
		$this->assertTrue(str_contains($response['body'][0]['message'] ?? '', $message), $label.', la phrase dit « '.$message.' », lu : '.($response['body'][0]['message'] ?? ''));

	}

	/** Un régime de TVA que le régime fiscal n'admet pas reste tant que ce dernier ne change pas, par l'API comme par la page. */
	public function testTheVatSystemFollowsAChangeOfTaxSystem(): void {

		$getVat = fn(FinancialYear $eFinancialYear): array => FinancialYear::model()
			->select(['vatSystem', 'vatFrequency'])
			->whereId($eFinancialYear)
			->get()
			->extracts(['vatSystem', 'vatFrequency']);

		$vat = ['vatSystem' => FinancialYear::REEL_NORMAL, 'vatFrequency' => FinancialYear::MONTHLY];

		foreach([TRUE, FALSE] as $hasVat) {

			$label = self::getRegimeLabel(FinancialYear::ACCOUNTING, $hasVat);

			$this->setRegime(FinancialYear::ACCOUNTING, $hasVat);

			foreach(['API', 'page'] as $way) {

				$eFinancialYear = $this->setFinancialYear(['taxSystem' => FinancialYear::BA_REEL_SIMPLIFIE, 'incomeTax' => FinancialYear::IR, 'legalCategory' => 5499, 'associates' => NULL, 'plan' => FinancialYear::AGRICULTURAL] + $vat);

				foreach([
					'même régime fiscal' => [['associates' => 3], $vat],
					'autre régime fiscal' => [['taxSystem' => FinancialYear::BA_REEL_NORMAL, 'accountingType' => FinancialYear::ACCRUAL], ['vatSystem' => NULL, 'vatFrequency' => NULL]],
				] as $case => [$changes, $expected]) {

					if($way === 'API') {

						$response = $this->putRead($eFinancialYear, $changes);

						$this->assertEquals(200, $response['status'], $label.$case.' : '.json_encode($response['body']));

					} else {

						$stored = FinancialYearLib::getById($eFinancialYear['id'])->extracts(['startDate', 'endDate', 'taxSystem', 'incomeTax', 'legalCategory', 'accountingMode', 'accountingType', 'plan']);

						$thrown = $this->replayPage('financialYear/index', 'doUpdate', 'POST', \user\UserLib::getByEmail(\structure\FixtureLib::AUTHOR), array_map(strval(...), [
							'structure' => $this->eStructure['id'],
							'id' => $eFinancialYear['id'],
						] + $changes + $stored));

						$this->assertTrue($thrown instanceof \ReloadAction, $label.$case.', la page enregistre : '.$this->describeThrown($thrown));

						FinancialYearLib::deleteCache($this->eStructure);

					}

					$this->assertEquals($expected, $getVat($eFinancialYear), $label.$way.', '.$case);

				}

			}

		}

	}

	/** Chaque valeur que le régime remplaçait est refusée à la création, et celle que la phrase conseille est écrite. */
	public function testCreateRefusesWhatTheRegimeReplaces(): void {

		$this->releaseOpenFinancialYear();

		$real = ['taxSystem' => FinancialYear::BA_REEL_SIMPLIFIE, 'incomeTax' => FinancialYear::IR, 'accountingMode' => FinancialYear::ACCOUNTING];
		$realNormal = ['taxSystem' => FinancialYear::BA_REEL_NORMAL] + $real;
		$microEnterprise = ['taxSystem' => FinancialYear::MICRO_ENTREPRISE];

		foreach([
			'livre des recettes au réel' => ['accountingMode', FinancialYear::CASH_RECEIPTS, 'Envoyez accounting', FinancialYear::ACCOUNTING, $real],
			'trésorerie au réel normal' => ['accountingType', FinancialYear::CASH, 'Envoyez accrual', FinancialYear::ACCRUAL, $realNormal],
			'engagement au livre des recettes' => ['accountingType', FinancialYear::ACCRUAL, 'Envoyez cash', FinancialYear::CASH, []],
			'plan agricole d\'une micro-entreprise' => ['plan', FinancialYear::AGRICULTURAL, 'Envoyez general', FinancialYear::GENERAL, $microEnterprise],
		] as $label => [$property, $value, $message, $valueAdvised, $values]) {

			$financialYears = FinancialYear::model()->count();

			$this->assertUnavailable($property, $message, $this->callApi('POST', 'financialYear', [$property => $value] + $values + self::BODY), $label);
			$this->assertEquals($financialYears, FinancialYear::model()->count(), $label.', aucun exercice créé');

			$this->assertCreated([$property => $valueAdvised] + $values, $label.', la valeur conseillée');

		}

	}

	/** Ce que le régime laisse au choix s'écrit comme envoyé, sans refus. */
	public function testCreateKeepsWhatTheRegimeLeavesOpen(): void {

		$this->releaseOpenFinancialYear();

		foreach([
			'réel simplifié en trésorerie' => ['taxSystem' => FinancialYear::BA_REEL_SIMPLIFIE, 'incomeTax' => FinancialYear::IR, 'accountingMode' => FinancialYear::ACCOUNTING],
			'micro-BA en comptabilité complète, à l\'engagement' => ['accountingMode' => FinancialYear::ACCOUNTING, 'accountingType' => FinancialYear::ACCRUAL],
			'micro-entreprise en comptabilité complète, à l\'engagement' => ['taxSystem' => FinancialYear::MICRO_ENTREPRISE, 'accountingMode' => FinancialYear::ACCOUNTING, 'accountingType' => FinancialYear::ACCRUAL, 'plan' => FinancialYear::GENERAL],
		] as $label => $values) {
			$this->assertCreated($values, $label);
		}

	}

	/** La modification remplaçait la tenue ou le type, dans une comptabilité complète comme au livre des recettes. */
	public function testUpdateRefusesWhatTheRegimeReplaces(): void {

		$this->eachRegime(function(string $accountingMode, bool $hasVat) {

			$label = self::getRegimeLabel($accountingMode, $hasVat);

			$this->setRegime($accountingMode, $hasVat);

			if($accountingMode === FinancialYear::CASH_RECEIPTS) {

				$eFinancialYear = $this->setFinancialYear(['taxSystem' => FinancialYear::MICRO_BA, 'incomeTax' => NULL]);
				$before = $this->read($eFinancialYear);

				$this->assertUnavailable('accountingType', 'Envoyez cash', $this->put($eFinancialYear, ['accountingMode' => FinancialYear::CASH_RECEIPTS, 'accountingType' => FinancialYear::ACCRUAL]), $label.'engagement');
				$this->assertEquals($before, $this->read($eFinancialYear), $label.'exercice inchangé');

				$response = $this->put($eFinancialYear, ['accountingMode' => FinancialYear::CASH_RECEIPTS, 'accountingType' => FinancialYear::CASH]);
				$this->assertEquals(200, $response['status'], $label.'la valeur conseillée : '.json_encode($response['body']));

				return;

			}

			$eFinancialYear = $this->setFinancialYear(['taxSystem' => FinancialYear::BA_REEL_NORMAL, 'incomeTax' => FinancialYear::IR]);
			$before = $this->read($eFinancialYear);
			$real = ['taxSystem' => FinancialYear::BA_REEL_NORMAL, 'incomeTax' => FinancialYear::IR, 'accountingMode' => FinancialYear::ACCOUNTING, 'accountingType' => FinancialYear::ACCRUAL];

			$this->assertUnavailable('accountingMode', 'Envoyez accounting', $this->put($eFinancialYear, ['accountingMode' => FinancialYear::CASH_RECEIPTS] + $real), $label.'livre des recettes au réel');
			$this->assertUnavailable('accountingType', 'Envoyez accrual', $this->put($eFinancialYear, ['accountingType' => FinancialYear::CASH] + $real), $label.'trésorerie au réel normal');
			$this->assertEquals($before, $this->read($eFinancialYear), $label.'exercice inchangé');

			$response = $this->put($eFinancialYear, $real);
			$this->assertEquals(200, $response['status'], $label.'les valeurs conseillées : '.json_encode($response['body']));

		});

	}

	/** Un exercice relu se renvoie sans rien changer, dans les quatre régimes, et un autre plan est refusé comme avant. */
	public function testTheReadBodyIsAccepted(): void {

		$this->eachRegime(function(string $accountingMode, bool $hasVat) {

			$label = self::getRegimeLabel($accountingMode, $hasVat);

			$this->setRegime($accountingMode, $hasVat);

			$isCashReceipts = ($accountingMode === FinancialYear::CASH_RECEIPTS);

			foreach($isCashReceipts ? [FinancialYear::MICRO_BA] : [FinancialYear::BA_REEL_SIMPLIFIE, FinancialYear::BA_REEL_NORMAL, FinancialYear::MICRO_BA] as $taxSystem) {

				$eFinancialYear = $this->setFinancialYear(['taxSystem' => $taxSystem, 'incomeTax' => ($taxSystem === FinancialYear::MICRO_BA) ? NULL : FinancialYear::IR]);
				$before = $this->read($eFinancialYear);

				$response = $this->putRead($eFinancialYear);

				$this->assertEquals(200, $response['status'], $label.$taxSystem.' : '.json_encode($response['body']));
				$this->assertEquals($before, $this->read($eFinancialYear), $label.$taxSystem.', exercice inchangé');

				$response = $this->putRead($eFinancialYear, ['plan' => FinancialYear::GENERAL]);

				$this->assertEquals([400, ['property_not_written']], [$response['status'], array_column($response['body'], 'code')], $label.$taxSystem.', un autre plan : '.json_encode($response['body']));

			}

		});

	}

	/** Refusé sous ces codes, l'exercice restant tel quel. */
	private function assertJudged(FinancialYear $eFinancialYear, array $changes, array $codes, string $label): void {

		[$response, , $isSame] = $this->putReadCounting('financialYear/{id}', $eFinancialYear, $changes);

		$this->assertEquals([400, $codes, TRUE], [$response['status'], array_column($response['body'], 'code'), $isSame], $label.' : '.json_encode($response['body']));

	}

	/**
	 * Un réel enregistré sans impôt se renvoie sans lui, même quand un autre champ change. Un autre régime le demande, et
	 * l'impôt donné ne se retire plus. Le micro n'en porte pas.
	 */
	public function testAStoredMissingIncomeTaxIsAccepted(): void {

		$this->eachRegime(function(string $accountingMode, bool $hasVat) {

			$label = self::getRegimeLabel($accountingMode, $hasVat);

			$this->setRegime($accountingMode, $hasVat);

			$isCashReceipts = ($accountingMode === FinancialYear::CASH_RECEIPTS);

			$eFinancialYear = $this->setFinancialYear([
				'taxSystem' => $isCashReceipts ? FinancialYear::MICRO_BA : FinancialYear::BA_REEL_SIMPLIFIE,
				'incomeTax' => NULL,
				'legalCategory' => \structure\StructureSetting::CATEGORIE_JURIDIQUE_SARL,
				'associates' => 2,
			]);

			$before = $this->read($eFinancialYear);

			[$response, $writes, $isSame] = $this->putReadCounting('financialYear/{id}', $eFinancialYear);

			$this->assertEquals([200, 0, TRUE], [$response['status'], $writes, $isSame], $label.'tel que lu : '.json_encode($response['body']));

			$response = $this->putRead($eFinancialYear, ['associates' => 3]);

			$this->assertEquals([200, 3, $before], [$response['status'], $response['body']['associates'] ?? NULL, $this->read($eFinancialYear)], $label.'un autre nombre d\'associés : '.json_encode($response['body']));

			$this->assertJudged($eFinancialYear, ['taxSystem' => $isCashReceipts ? FinancialYear::BA_REEL_SIMPLIFIE : FinancialYear::BA_REEL_NORMAL, 'accountingMode' => FinancialYear::ACCOUNTING], ['FinancialYear::incomeTax.required'], $label.'un autre régime');

			if($isCashReceipts) {
				$this->assertJudged($eFinancialYear, ['incomeTax' => FinancialYear::IR], ['FinancialYear::incomeTax.micro'], $label.'un impôt au micro');
				return;
			}

			$response = $this->putRead($eFinancialYear, ['incomeTax' => FinancialYear::IS]);

			$this->assertEquals([200, FinancialYear::IS], [$response['status'], $this->read($eFinancialYear)['incomeTax']], $label.'l\'impôt donné : '.json_encode($response['body']));
			$this->assertJudged($eFinancialYear, ['incomeTax' => NULL], ['FinancialYear::incomeTax.required'], $label.'l\'impôt retiré');

		});

	}

	/** Un GAEC enregistré sans sa forme ni ses associés se renvoie sans eux. Une société qui devient un GAEC les doit. */
	public function testAStoredGaecWithoutInformationIsAccepted(): void {

		$this->eachRegime(function(string $accountingMode, bool $hasVat) {

			$label = self::getRegimeLabel($accountingMode, $hasVat);

			$this->setRegime($accountingMode, $hasVat);

			$isCashReceipts = ($accountingMode === FinancialYear::CASH_RECEIPTS);
			$gaec = \structure\StructureSetting::CATEGORIE_GAEC;

			$set = fn(int $legalCategory, ?string $gaecFormat, ?int $associates): FinancialYear => $this->setFinancialYear([
				'taxSystem' => $isCashReceipts ? FinancialYear::MICRO_BA : FinancialYear::BA_REEL_SIMPLIFIE,
				'incomeTax' => $isCashReceipts ? NULL : FinancialYear::IR,
				'legalCategory' => $legalCategory,
				'gaecFormat' => $gaecFormat,
				'associates' => $associates,
			]);

			foreach([[NULL, NULL], [NULL, 3], [FinancialYear::TOTAL, NULL]] as [$gaecFormat, $associates]) {

				$case = $label.json_encode([$gaecFormat, $associates]);
				$eFinancialYear = $set($gaec, $gaecFormat, $associates);

				[$response, $writes, $isSame] = $this->putReadCounting('financialYear/{id}', $eFinancialYear);

				$this->assertEquals([200, 0, TRUE], [$response['status'], $writes, $isSame], $case.', tel que lu : '.json_encode($response['body']));

			}

			// L'un se complète sans l'autre
			$eFinancialYear = $set($gaec, NULL, NULL);
			$response = $this->putRead($eFinancialYear, ['associates' => 3]);

			$this->assertEquals([200, 3, NULL], [$response['status'], $response['body']['associates'] ?? NULL, $response['body']['gaecFormat'] ?? NULL], $label.'le nombre d\'associés seul : '.json_encode($response['body']));

			$this->assertJudged($set($gaec, FinancialYear::TOTAL, 3), ['gaecFormat' => NULL, 'associates' => NULL], ['FinancialYear::gaecFormat.gaec', 'FinancialYear::associates.gaec'], $label.'la forme et le nombre retirés');

			$this->assertJudged($set(\structure\StructureSetting::CATEGORIE_JURIDIQUE_SARL, NULL, NULL), ['legalCategory' => $gaec], ['FinancialYear::gaecFormat.gaec', 'FinancialYear::associates.gaec'], $label.'une société qui devient un GAEC');

		});

	}

	/** Un exercice clos reste ouvert à ces trois champs pour la liasse : renvoyé tel quel, il n'écrit rien, journal compris. */
	public function testAReadClosedFinancialYearWritesNothing(): void {

		$this->eachRegime(function(string $accountingMode, bool $hasVat) {

			$label = self::getRegimeLabel($accountingMode, $hasVat);

			$this->setRegime($accountingMode, $hasVat);

			$isCashReceipts = ($accountingMode === FinancialYear::CASH_RECEIPTS);
			$eFinancialYear = $this->getClosedFinancialYear();

			foreach([\structure\StructureSetting::CATEGORIE_GAEC, \structure\StructureSetting::CATEGORIE_JURIDIQUE_SARL] as $legalCategory) {

				FinancialYear::model()->update($eFinancialYear, [
					'taxSystem' => $isCashReceipts ? FinancialYear::MICRO_BA : FinancialYear::BA_REEL_SIMPLIFIE,
					'incomeTax' => NULL,
					'legalCategory' => $legalCategory,
					'gaecFormat' => NULL,
					'associates' => NULL,
				]);
				FinancialYearLib::deleteCache($this->eStructure);

				[$response, $writes, $isSame] = $this->putReadCounting('financialYear/{id}', $eFinancialYear);

				$this->assertEquals([200, 0, TRUE], [$response['status'], $writes, $isSame], $label.$legalCategory.' : '.json_encode($response['body']));

			}

			// Le compteur sait voir une écriture
			[$response, $writes, $isSame] = $this->putReadCounting('financialYear/{id}', $eFinancialYear, ['associates' => 2]);

			$this->assertEquals([200, TRUE, FALSE], [$response['status'], $writes > 0, $isSame], $label.'un nombre d\'associés : '.json_encode($response['body']));

		});

	}

	/** Le formulaire poste la tenue et le type qu'il grise : le régime les remplace sans refus, comme avant. */
	public function testTheScreenIsNotRefused(): void {

		$eFinancialYear = $this->setFinancialYear(['taxSystem' => FinancialYear::MICRO_BA, 'incomeTax' => NULL, 'accountingMode' => FinancialYear::ACCOUNTING, 'accountingType' => FinancialYear::ACCRUAL]);
		$eFinancialYear = FinancialYearLib::getById($eFinancialYear['id']);
		$eFinancialYear['nOperation'] = 0; // Que la page compte avant de construire

		$fw = new \FailWatch();

		$eFinancialYear->build(['taxSystem', 'incomeTax', 'accountingMode', 'accountingType'], [
			'taxSystem' => FinancialYear::BA_REEL_NORMAL,
			'incomeTax' => FinancialYear::IR,
			'accountingMode' => FinancialYear::CASH_RECEIPTS,
			'accountingType' => FinancialYear::CASH,
		], new \PropertyList('update'));

		$this->assertTrue($fw->ok(), json_encode($fw->get()));
		$this->assertEquals([FinancialYear::ACCOUNTING, FinancialYear::ACCRUAL], [$eFinancialYear['accountingMode'], $eFinancialYear['accountingType']]);

	}

}
?>
