<?php
namespace asset;

require_once(LIME_DIRECTORY.'/base/structure/test/PageReplayFixture.php');

/**
 * Un bien déjà amorti en partie, créé par l'API avec le cumul de son dernier bilan. `POST asset` répondait 201 en
 * remplaçant ce cumul par celui du plan, là où l'import d'un fichier le garde.
 *
 * Le montant déclaré fait foi. 0 demande le calcul, et `PUT` corrige ensuite. Un bien qui peut porter un dérogatoire,
 * que l'API ne reçoit pas, se déclare à l'écran, qu'il le puisse dès sa création ou par une modification.
 *
 * 12 000 € en service le 01/01/2023, sur 60 mois, repris au 01/01/2026 : le plan a amorti 3 × 2 400 = 7 200 €.
 *
 * Structure F1 du décor : 2024 et 2025 clos, 2026 et 2027 ouverts.
 *
 * Lancement : dev/test package=asset file=AssetResumedApi
 */
class AssetResumedApiTest extends \account\AccountingApiTest {

	use \structure\PageReplayFixture;

	const NOW = '2026-06-15 12:00:00';

	const START = '2023-01-01';
	const RESUME = '2026-01-01';

	const THEORETICAL = 7200.0;
	const DECLARED = 6500.0;
	const DECLARED_OTHER = 6300.0;

	public function setUp(): void {

		parent::setUp();

		$this->setClock(self::NOW);

		\user\ConnectionLib::setOnline((\api\ApiSetting::$devAccessTokenUser)($this->eStructure['id'])); // L'auteur d'une fiche importée

	}

	/** L'exercice connecté est celui que l'API et l'import prennent. */
	protected function setRegime(string $accountingMode, bool $hasVat): void {

		parent::setRegime($accountingMode, $hasVat);

		\structure\StructureLib::loadAccountingApi(\structure\Structure::getConnected());

	}

	/** Les deux régimes d'une comptabilité complète, posés l'un après l'autre. */
	private function eachAccounting(): \Generator {

		foreach([TRUE, FALSE] as $hasVat) {
			$this->setRegime(\financialYear\FinancialYear::ACCOUNTING, $hasVat);
			yield self::getRegimeLabel(\financialYear\FinancialYear::ACCOUNTING, $hasVat);
		}

	}

	/** Un corps que chaque tenue accepte : au livre des recettes, null là où la référence le demande. */
	private function getBody(array $values = [], string $accountingMode = \financialYear\FinancialYear::ACCOUNTING): array {

		$isCashReceipts = ($accountingMode === \financialYear\FinancialYear::CASH_RECEIPTS);

		return $values + [
			'accountNumber' => '2154',
			'accountLabel' => $isCashReceipts ? NULL : '21540000',
			'description' => 'TEST API reprise '.uniqid(),
			'value' => 12000.0,
			'residualValue' => 0.0,
			'economicMode' => $isCashReceipts ? NULL : Asset::LINEAR,
			'economicDuration' => $isCashReceipts ? NULL : 60,
			'economicAmortization' => 0,
			'fiscalMode' => $isCashReceipts ? NULL : Asset::LINEAR,
			'fiscalDuration' => 60,
			'acquisitionDate' => self::START,
			'acquisitionVat' => NULL,
			'startDate' => self::START,
			'resumeDate' => self::RESUME,
		];

	}

	private function create(array $body, string $label): Asset {

		$response = $this->callApi('POST', 'asset', $body);

		$this->assertEquals(201, $response['status'], $label.' : '.json_encode($response['body'], JSON_UNESCAPED_UNICODE));

		return AssetLib::getById($response['body']['id']);

	}

	private function put(Asset $eAsset, array $body): array {

		unset($body['resumeDate']);

		return $this->callApi('PUT', 'asset/{id}', $body, ['id' => $eAsset['id']]);

	}

	/** L'écran, qui montre les deux champs, garde les deux montants du bilan. */
	private function declareOnScreen(Asset $eAsset, array $body, string $label): void {

		$thrown = $this->replayPage('asset/index', 'doUpdate', 'POST', AssetFixtureTest::getUserByStructure($this->eStructure), [
			'structure' => $this->eStructure['id'],
			'id' => $eAsset['id'],
			'economicAmortization' => self::DECLARED,
			'excessAmortization' => 450.0,
			'economicDurationScale' => 'month',
			'fiscalDurationScale' => 'month',
		] + $body, address: ['financialYear' => \structure\Structure::getConnected()['eFinancialYear']['id']]);

		$this->assertTrue($thrown instanceof \ReloadAction, $label.', la modification à l\'écran : '.$this->describeThrown($thrown));
		$this->assertEquals([self::DECLARED, 450.0], array_slice(self::getAmounts(AssetLib::getById($eAsset['id'])), 0, 2), $label.', les deux montants déclarés à l\'écran');

	}

	private function assertEditable(Asset $eAsset, array $body, string $label): void {

		$response = $this->put($eAsset, ['description' => 'Modifiée'] + $body);

		$this->assertEquals([200, 'Modifiée'], [$response['status'], $response['body']['description'] ?? NULL], $label.' : '.json_encode($response['body'], JSON_UNESCAPED_UNICODE));

	}

	private function assertRefused(string $code, array $response, string $label): void {
		$this->assertEquals([400, [$code]], [$response['status'], array_column($response['body'], 'code')], $label.' : '.json_encode($response['body'], JSON_UNESCAPED_UNICODE));
	}

	/** Le cumul, le solde du 145 et ce que le plan dote encore, tels que la fiche les donne à la clôture. */
	private static function getAmounts(Asset $eAsset): array {

		return [
			(float)$eAsset['economicAmortization'],
			round($eAsset['excessAmortization'] - $eAsset['excessRecovery'], 2),
			$eAsset->isAmortizable() ? array_map(floatval(...), array_column(AmortizationLib::computeTable($eAsset), 'amortizationValue')) : [],
		];

	}

	/** Au livre des recettes, aucun amortissement ne s'écrit : le cumul s'y refuse, comme avant. */
	public function testEachRegimeKeepsTheDeclaredAmount(): void {

		$this->eachRegime(function(string $accountingMode, bool $hasVat) {

			$this->setRegime($accountingMode, $hasVat);

			$label = self::getRegimeLabel($accountingMode, $hasVat);

			if($accountingMode === \financialYear\FinancialYear::CASH_RECEIPTS) {

				$this->assertRefused('Asset::economicAmortization.notAllowed', $this->callApi('POST', 'asset', $this->getBody(['economicAmortization' => self::DECLARED], $accountingMode)), $label.'un cumul');
				$this->assertEquals([0.0, 0.0, []], self::getAmounts($this->create($this->getBody([], $accountingMode), $label)), $label.'aucun cumul');

				return;

			}

			$this->assertEquals([self::DECLARED, 0.0, [2400.0, 2400.0, 700.0]], self::getAmounts($this->create($this->getBody(['economicAmortization' => self::DECLARED], $accountingMode), $label)), $label.'moins que le plan');
			$this->assertEquals([8000.0, 0.0, [2400.0, 1600.0]], self::getAmounts($this->create($this->getBody(['economicAmortization' => 8000], $accountingMode), $label)), $label.'plus que le plan');
			$this->assertEquals([self::DECLARED, 0.0], array_slice(self::getAmounts($this->create($this->getBody(['economicAmortization' => self::DECLARED, 'economicMode' => Asset::DEGRESSIVE, 'fiscalMode' => Asset::DEGRESSIVE], $accountingMode), $label)), 0, 2), $label.'au dégressif');

		});

	}

	/** 0 rend le cumul du plan, que `PUT` corrige, y compris pour revenir à 0. */
	public function testZeroIsComputedThenCorrected(): void {

		foreach($this->eachAccounting() as $label) {

			$body = $this->getBody();
			$eAsset = $this->create($body, $label);

			$this->assertEquals([self::THEORETICAL, 0.0, [2400.0, 2400.0]], self::getAmounts($eAsset), $label.'0 rend le cumul du plan');

			foreach([self::DECLARED, 0.0] as $economicAmortization) {

				$this->assertEquals(200, $this->put($eAsset, ['economicAmortization' => $economicAmortization] + $body)['status'], $label.'le corps entier');
				$this->assertEquals($economicAmortization, (float)AssetLib::getById($eAsset['id'])['economicAmortization'], $label.$economicAmortization.' par le corps entier');

			}

			$this->assertEquals(200, $this->put($eAsset, ['properties' => ['economicAmortization'], 'economicAmortization' => self::DECLARED_OTHER])['status'], $label.'le champ seul');
			$this->assertEquals(self::DECLARED_OTHER, (float)AssetLib::getById($eAsset['id'])['economicAmortization'], $label.'le champ seul');

		}

	}

	/** Les mêmes montants, que le bien arrive par un fichier ou par l'API. */
	public function testAnImportedAssetHasTheSameAmounts(): void {

		$this->setRegime(\financialYear\FinancialYear::ACCOUNTING, TRUE);

		$eFinancialYear = $this->findFinancialYearByYear('2026');

		foreach([
			'linéaire' => [],
			'dégressif' => ['economicMode' => Asset::DEGRESSIVE, 'fiscalMode' => Asset::DEGRESSIVE],
			'fiscal plus long' => ['fiscalDuration' => 84],
		] as $name => $values) {

			$body = $this->getBody($values + ['economicAmortization' => self::DECLARED]);

			CsvLib::importAssets($eFinancialYear, [array_intersect_key($body, array_flip(['value', 'residualValue', 'economicMode', 'economicDuration', 'fiscalMode', 'fiscalDuration', 'economicAmortization', 'acquisitionDate', 'startDate'])) + [
				'accountId' => \account\Account::model()->select('id')->whereClass('2154')->whereFinancialYear($eFinancialYear)->get()['id'],
				'account' => '2154',
				'description' => 'Importé '.$body['description'],
			]]);

			$eAssetImported = AssetLib::getById(Asset::model()->select('id')->whereDescription('Importé '.$body['description'])->get()['id']);

			$this->assertEquals(self::DECLARED, (float)$eAssetImported['economicAmortization'], $name.', le montant du fichier');
			$this->assertEquals(self::getAmounts($eAssetImported), self::getAmounts($this->create($body, $name)), $name.', les montants de l\'API');

		}

	}

	/**
	 * Le plan fiscal peut devancer le comptable de ces biens : leur bilan porte un 145 que l'API ne reçoit pas. Avec un
	 * cumul, la création est refusée. Avec 0, le plan propose les deux montants, et l'écran seul les corrige.
	 */
	public function testAnAssetWithExcessIsDeclaredOnScreen(): void {

		foreach($this->eachAccounting() as $regime) {

			foreach([
				'fiscal dégressif' => ['fiscalMode' => Asset::DEGRESSIVE],
				'fiscal plus court' => ['fiscalDuration' => 48],
				'valeur résiduelle' => ['residualValue' => 2000.0],
			] as $name => $values) {

				$label = $regime.$name;
				$body = $this->getBody($values);
				$assets = Asset::model()->count();

				$this->assertRefused('Asset::economicAmortization.excess', $this->callApi('POST', 'asset', ['economicAmortization' => self::DECLARED] + $body), $label);
				$this->assertEquals($assets, Asset::model()->count(), $label.', aucune fiche créée');

				$eAsset = $this->create($body, $label.', 0');
				$amounts = self::getAmounts($eAsset);

				$this->assertTrue($amounts[0] > 0 and $amounts[1] > 0, $label.', 0 rend les deux montants du plan : '.json_encode($amounts));

				foreach([self::DECLARED, 0] as $economicAmortization) {
					$this->assertRefused('Asset::economicAmortization.excess', $this->put($eAsset, ['economicAmortization' => $economicAmortization] + $body), $label.', '.$economicAmortization.' par PUT');
					$this->assertRefused('Asset::economicAmortization.excess', $this->put($eAsset, ['properties' => ['economicAmortization'], 'economicAmortization' => $economicAmortization]), $label.', '.$economicAmortization.' seul par PUT');
				}

				$this->assertEditable($eAsset, ['economicAmortization' => $amounts[0]] + $body, $label.', le montant enregistré, renvoyé');
				$this->assertEquals($amounts, self::getAmounts(AssetLib::getById($eAsset['id'])), $label.', les montants ne changent pas');

				$this->declareOnScreen($eAsset, $body, $label);

				// Les deux montants sont déclarés : la fiche reste modifiable par l'API, y compris sur ce qui ouvre le dérogatoire
				$response = $this->put($eAsset, ['properties' => ['residualValue', 'fiscalDuration'], 'residualValue' => 1000.0, 'fiscalDuration' => 36]);

				$this->assertEquals([200, 36], [$response['status'], $response['body']['fiscalDuration'] ?? NULL], $label.', une fiche déclarée à l\'écran : '.json_encode($response['body'], JSON_UNESCAPED_UNICODE));
				$this->assertEquals([self::DECLARED, 450.0], array_slice(self::getAmounts(AssetLib::getById($eAsset['id'])), 0, 2), $label.', les montants déclarés ne changent pas');

			}

			// Deux plans égaux qui portent un 145 déclaré : aucun n'est possible, et la fiche reste modifiable
			$label = $regime.'plans égaux';
			$body = $this->getBody();
			$eAsset = $this->create($body, $label);

			$this->declareOnScreen($eAsset, $body, $label);

			$this->assertEditable($eAsset, ['economicAmortization' => self::DECLARED] + $body, $label);

		}

	}

	/**
	 * Le bien linéaire garde son cumul, puis une modification rend le 145 possible, sans que l'API en reçoive le solde :
	 * la fiche porterait un 145 nul que personne n'a déclaré. Un cumul nul n'en a pas à côté de lui.
	 */
	public function testAChangeWhichOpensTheExcessIsRefused(): void {

		$degressive = ['economicMode' => Asset::DEGRESSIVE, 'fiscalMode' => Asset::DEGRESSIVE];
		$grant = ['accountNumber' => '131', 'accountLabel' => '13100000', 'fiscalDuration' => 48];
		$modes = ['acquisitionDate', 'economicMode', 'fiscalMode', 'startDate'];

		foreach($this->eachAccounting() as $regime) {

			foreach([
				'durée fiscale' => [[], ['fiscalDuration' => 48], ['fiscalDuration']],
				'durée comptable' => [[], ['economicDuration' => 84], ['economicDuration']],
				'mode fiscal' => [[], ['fiscalMode' => Asset::DEGRESSIVE], $modes],
				'mode comptable' => [$degressive, ['economicMode' => Asset::LINEAR], $modes],
				'valeur résiduelle' => [[], ['residualValue' => 2000.0], ['residualValue']],
				'compte' => [$grant, ['accountNumber' => '2154', 'accountLabel' => '21540000'], ['accountNumber', 'accountLabel']],
				'durée fiscale et cumul' => [[], ['fiscalDuration' => 48], ['fiscalDuration', 'economicAmortization']],
			] as $name => [$values, $change, $properties]) {

				$label = $regime.$name;
				$body = $this->getBody($values + ['economicAmortization' => self::DECLARED]);
				$eAsset = $this->create($body, $label);
				$changeSaved = array_intersect_key($body, $change);

				$this->assertRefused('Asset::economicAmortization.excess', $this->put($eAsset, ['properties' => $properties] + array_intersect_key($change + $body, array_flip($properties))), $label);
				$this->assertRefused('Asset::economicAmortization.excess', $this->put($eAsset, $change + $body), $label.', le corps entier');

				$eAssetRefused = AssetLib::getById($eAsset['id']);

				$this->assertEquals([$changeSaved, self::DECLARED], [$eAssetRefused->extracts(array_keys($changeSaved)), (float)$eAssetRefused['economicAmortization']], $label.', la fiche ne change pas');

				$this->assertEditable($eAsset, $body, $label.', la fiche renvoyée');
				$this->assertEditable($eAsset, ['properties' => ['description']], $label.', la description seule');
				$this->assertEquals(200, $this->put($eAsset, ['properties' => ['economicAmortization'], 'economicAmortization' => 0])['status'], $label.', le cumul remis à 0');

				$response = $this->put($eAsset, ['properties' => $properties, 'economicAmortization' => 0] + array_intersect_key($change + $body, array_flip($properties)));

				$this->assertEquals([200, 0.0], [$response['status'], (float)AssetLib::getById($eAsset['id'])['economicAmortization']], $label.', sans cumul enregistré : '.json_encode($response['body'], JSON_UNESCAPED_UNICODE));

			}

		}

	}

	/** Le plan a calculé un 145 à la création. Remplacer le cumul en fermant le dérogatoire le laisserait sur la fiche, jamais repris. */
	public function testACalculatedExcessIsNotLeftBehind(): void {

		foreach($this->eachAccounting() as $label) {

			$body = $this->getBody(['fiscalMode' => Asset::DEGRESSIVE]);
			$eAsset = $this->create($body, $label);
			$amounts = self::getAmounts($eAsset);

			$this->assertTrue($amounts[1] > 0.0, $label.'le plan a calculé un dérogatoire : '.json_encode($amounts));

			$change = ['fiscalMode' => Asset::LINEAR, 'economicAmortization' => self::DECLARED];
			$properties = ['acquisitionDate', 'economicMode', 'fiscalMode', 'startDate', 'economicAmortization'];

			$this->assertRefused('Asset::economicAmortization.excess', $this->put($eAsset, $change + $body), $label.'le corps entier');
			$this->assertRefused('Asset::economicAmortization.excess', $this->put($eAsset, ['properties' => $properties] + array_intersect_key($change + $body, array_flip($properties))), $label.'les champs seuls');
			$this->assertEquals($amounts, self::getAmounts(AssetLib::getById($eAsset['id'])), $label.'les montants ne changent pas');

		}

	}

	/** Un plan qui part à la reprise n'a encore rien amorti : un cumul déclaré l'éteignait, sans dotation ni signal. */
	public function testAPlanNotStartedHasNoAmount(): void {

		$degressive = ['economicMode' => Asset::DEGRESSIVE, 'fiscalMode' => Asset::DEGRESSIVE, 'acquisitionDate' => self::RESUME, 'startDate' => self::RESUME];

		foreach($this->eachAccounting() as $label) {


			foreach([
				'dégressif acquis le jour de la reprise' => $degressive,
				'linéaire mis en service après elle' => ['fiscalMode' => Asset::DEGRESSIVE, 'acquisitionDate' => '2025-12-15', 'startDate' => '2026-01-10'],
			] as $name => $values) {

				$body = $this->getBody($values);

				$this->assertRefused('Asset::economicAmortization.unstarted', $this->callApi('POST', 'asset', ['economicAmortization' => 300.0] + $body), $label.$name);
				$this->assertEquals(0.0, (float)$this->create($body, $label.$name.', 0')['economicAmortization'], $label.$name.', 0 reste 0');

			}

			// Deux plans linéaires partis le jour de la reprise n'ont pas de reprise du tout
			$this->assertRefused('Asset::resumeDate.inconsistent', $this->callApi('POST', 'asset', $this->getBody(['acquisitionDate' => self::RESUME, 'startDate' => self::RESUME, 'economicAmortization' => 12000.0])), $label.'linéaire');

			// La veille, le plan est parti : le montant déclaré est gardé
			$this->assertEquals(300.0, (float)$this->create($this->getBody(['acquisitionDate' => '2025-12-31', 'startDate' => '2025-12-31', 'economicAmortization' => 300.0] + $degressive), $label.'la veille')['economicAmortization'], $label.'la veille');

		}

	}

	/** Deux plans dégressifs dont le fiscal est plus long peuvent doter un 145. Le refus dit quoi envoyer et où corriger. */
	public function testTheRefusalTellsWhatToDo(): void {

		$this->setRegime(\financialYear\FinancialYear::ACCOUNTING, TRUE);

		$response = $this->callApi('POST', 'asset', $this->getBody(['economicMode' => Asset::DEGRESSIVE, 'fiscalMode' => Asset::DEGRESSIVE, 'fiscalDuration' => 84, 'economicAmortization' => self::DECLARED]));

		$this->assertRefused('Asset::economicAmortization.excess', $response, 'deux dégressifs, le fiscal plus long');

		$message = $response['body'][0]['message'] ?? '';
		$this->assertTrue(str_contains($message, 'envoyez 0') and str_contains($message, 'corrigez la fiche dans Ouvretaferme'), 'le geste est dit : '.$message);

	}

	/** Une propriété refusée à côté du cumul sort sous son seul nom : le 145 ne se juge pas sans elle. */
	public function testARefusedNeighbourIsNamedAlone(): void {

		$this->setRegime(\financialYear\FinancialYear::ACCOUNTING, TRUE);

		foreach(['accountLabel' => '99000000', 'residualValue' => -1, 'economicMode' => 'inconnu', 'economicDuration' => -1, 'fiscalMode' => 'inconnu', 'fiscalDuration' => -1] as $property => $value) {

			$response = $this->callApi('POST', 'asset', $this->getBody([$property => $value, 'economicAmortization' => self::DECLARED]));
			$codes = array_column($response['body'], 'code');

			$this->assertEquals(400, $response['status'], $property.' : '.json_encode($response['body'], JSON_UNESCAPED_UNICODE));
			$this->assertTrue($codes !== [] and array_all($codes, fn($code) => str_starts_with((string)$code, 'Asset::'.$property.'.')), $property.' est nommé, et seul : '.implode(', ', $codes));

		}

	}

	/** La colonne garde deux décimales : un montant sous le centime est un 0, il demande le calcul. */
	public function testLessThanACentIsZero(): void {

		$this->setRegime(\financialYear\FinancialYear::ACCOUNTING, TRUE);

		$this->assertEquals(self::THEORETICAL, self::getAmounts($this->create($this->getBody(['economicAmortization' => 1e-9]), 'sous le centime'))[0], 'le cumul du plan');

		$body = $this->getBody(['fiscalDuration' => 48, 'economicAmortization' => 1e-9]);
		$eAsset = $this->create($body, 'sous le centime, à dérogatoire');
		$amounts = self::getAmounts($eAsset);

		$this->assertTrue($amounts[0] === self::THEORETICAL and $amounts[1] > 0.0, 'les deux montants du plan : '.json_encode($amounts));

		$this->assertEditable($eAsset, ['economicAmortization' => $amounts[0] + 1e-9] + $body, 'le montant enregistré, au centime');

	}

	/** Une fiche d'avant le contrôle `unresumed` porte un cumul sans date de reprise : seul ce qui touche au 145 le fait juger. */
	public function testAnAmountWithoutResumeDateDoesNotBlockOtherChanges(): void {

		$this->setRegime(\financialYear\FinancialYear::ACCOUNTING, TRUE);

		$eAsset = $this->create($this->getBody(['economicAmortization' => self::DECLARED]), 'reprise');

		// Sans date de reprise, c'est l'acquisition qui situe la fiche : après 2025, dont le bilan clos la figerait
		Asset::model()->update($eAsset, ['resumeDate' => NULL, 'acquisitionDate' => self::RESUME, 'startDate' => self::RESUME]);

		foreach(['description' => 'Modifiée', 'value' => 13000.0] as $property => $value) {

			$response = $this->put($eAsset, ['properties' => [$property], $property => $value]);

			$this->assertEquals([200, $value, self::DECLARED], [$response['status'], AssetLib::getById($eAsset['id'])[$property], (float)AssetLib::getById($eAsset['id'])['economicAmortization']], $property.' : '.json_encode($response['body'], JSON_UNESCAPED_UNICODE));

		}

		$this->assertRefused('Asset::economicAmortization.unresumed', $this->put($eAsset, ['properties' => ['accountNumber', 'accountLabel'], 'accountNumber' => '2182', 'accountLabel' => '21820000']), 'le compte');

	}

	/** Le cumul enregistré est jugé avec ce qui change à côté de lui, sans que le client ait à le nommer. */
	public function testTheSavedAmountIsJudgedWithTheChange(): void {

		$this->eachRegime(function(string $accountingMode, bool $hasVat) {

			$this->setRegime($accountingMode, $hasVat);

			$label = self::getRegimeLabel($accountingMode, $hasVat);

			if($accountingMode === \financialYear\FinancialYear::CASH_RECEIPTS) {

				$response = $this->put($this->create($this->getBody([], $accountingMode), $label), ['properties' => ['fiscalDuration'], 'fiscalDuration' => 48]);

				$this->assertEquals([200, 48], [$response['status'], $response['body']['fiscalDuration'] ?? NULL], $label.'la durée d\'usage seule : '.json_encode($response['body'], JSON_UNESCAPED_UNICODE));

				return;

			}

			$body = $this->getBody(['economicAmortization' => self::DECLARED], $accountingMode);
			$eAsset = $this->create($body, $label);

			$this->assertRefused('Asset::economicAmortization.inconsistent', $this->put($eAsset, ['properties' => ['value', 'residualValue'], 'value' => 6000.0, 'residualValue' => 0.0]), $label.'une valeur sous le cumul');

			$response = $this->put($eAsset, ['properties' => ['value', 'residualValue'], 'value' => 13000.0, 'residualValue' => 0.0]);

			$this->assertEquals([200, 13000.0, self::DECLARED], [$response['status'], (float)($response['body']['value'] ?? 0), (float)($response['body']['economicAmortization'] ?? 0)], $label.'une valeur au-dessus : '.json_encode($response['body'], JSON_UNESCAPED_UNICODE));

		});

	}

}
?>
