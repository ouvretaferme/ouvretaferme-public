<?php
namespace asset;

require_once(LIME_DIRECTORY.'/base/structure/test/PageReplayFixture.php');

/**
 * Le cumul déjà amorti d'un bien ne dépasse pas sa valeur, quel que soit le champ envoyé. L'API acceptait la valeur ou le
 * cumul modifié seul, et rien ne bornait le dérogatoire.
 *
 * Au comptable, le cumul s'arrête à la valeur moins la résiduelle. Au fiscal, le solde du dérogatoire s'y ajoute,
 * l'excédent réintégré s'en retire, et la borne est la valeur entière. Une fiche déjà au-delà reste modifiable, tant que
 * l'écart n'augmente pas.
 *
 * Structure F1 du décor : 2024 et 2025 clos, 2026 et 2027 ouverts.
 *
 * Lancement : dev/test package=asset file=AmortizedBound
 */
class AmortizedBoundTest extends \account\AccountingApiTest {

	use \structure\PageReplayFixture;

	const NOW = '2026-06-15 12:00:00';
	const RESUME = '2026-01-01';

	public function setUp(): void {

		parent::setUp();

		$this->setClock(self::NOW);

		\user\ConnectionLib::setOnline((\api\ApiSetting::$devAccessTokenUser)($this->eStructure['id'])); // L'auteur d'une fiche importée

	}

	/** L'exercice connecté est celui que l'API et l'import prennent. */
	private function setTenue(string $accountingMode, bool $hasVat, string $accountingType): string {

		$this->setRegime($accountingMode, $hasVat);

		\financialYear\FinancialYear::model()->whereId('>', 0)->update(['accountingType' => $accountingType]);
		\financialYear\FinancialYearLib::deleteCache($this->eStructure);
		\structure\StructureLib::loadAccountingApi(\structure\Structure::getConnected());

		return $accountingType.', '.self::getRegimeLabel($accountingMode, $hasVat);

	}

	/** Une comptabilité avec et sans TVA, à l'engagement puis en trésorerie. */
	private function eachAccounting(): \Generator {

		yield $this->setTenue(\financialYear\FinancialYear::ACCOUNTING, TRUE, \financialYear\FinancialYear::ACCRUAL);
		yield $this->setTenue(\financialYear\FinancialYear::ACCOUNTING, FALSE, \financialYear\FinancialYear::CASH);

	}

	private function getBody(array $values = []): array {

		return $values + [
			'accountNumber' => '2154',
			'accountLabel' => '21540000',
			'description' => 'TEST borne '.uniqid(),
			'value' => 12500.0,
			'residualValue' => 0.0,
			'economicMode' => Asset::LINEAR,
			'economicDuration' => 60,
			'economicAmortization' => 0,
			'fiscalMode' => Asset::LINEAR,
			'fiscalDuration' => 60,
			'acquisitionDate' => '2023-01-01',
			'acquisitionVat' => NULL,
			'startDate' => '2023-01-01',
			'resumeDate' => self::RESUME,
		];

	}

	/**
	 * Une fiche reprise aux montants voulus. Ils se posent sans build(), qui refuserait une fiche déjà au-delà, un
	 * dérogatoire envoyé par l'API et l'excédent réintégré, que seule une cession partielle pose.
	 */
	private function createResumed(array $values, array $amounts): Asset {

		$response = $this->callApi('POST', 'asset', $this->getBody($values));

		$this->assertEquals(201, $response['status'], 'décor : '.json_encode($response['body'], JSON_UNESCAPED_UNICODE));

		Asset::model()->whereId($response['body']['id'])->update($amounts + ['excessAmortization' => 0.0, 'excessRecovery' => 0.0]);

		return AssetLib::getById($response['body']['id']);

	}

	/** Les codes du refus, une liste vide pour un envoi accepté et enregistré. Refusé, il ne change rien. */
	private function put(Asset $eAsset, array $change, string $label, bool $isWhole = FALSE): array {

		$properties = AssetLib::getPropertiesUpdate('api');
		$eAssetBefore = AssetLib::getById($eAsset['id']);

		$response = $this->callApi('PUT', 'asset/{id}', $isWhole ?
			$change + $eAssetBefore->extracts($properties) :
			$change + ['properties' => array_keys($change)],
		['id' => $eAsset['id']]);

		$codes = ($response['status'] === 200) ? [] : array_column($response['body'], 'code');
		$expected = ($codes === []) ? $change : $eAssetBefore->extracts(array_keys($change));

		$this->assertEquals(array_map(strval(...), $expected), array_map(strval(...), AssetLib::getById($eAsset['id'])->extracts(array_keys($change))), $label.' : '.json_encode($response['body'], JSON_UNESCAPED_UNICODE));

		return $codes;

	}

	/** Les codes du refus du formulaire entier à l'écran, une liste vide quand il est enregistré. */
	private function save(Asset $eAsset, array $change): array {

		$body = AssetLib::getById($eAsset['id'])->extracts(AssetLib::getPropertiesUpdate('api'));

		$thrown = $this->replayPage('asset/index', 'doUpdate', 'POST', AssetFixtureTest::getUserByStructure($this->eStructure), $change + [
			'structure' => $this->eStructure['id'],
			'id' => $eAsset['id'],
			'economicDurationScale' => 'month',
			'fiscalDurationScale' => 'month',
		] + $body, address: ['financialYear' => \structure\Structure::getConnected()['eFinancialYear']['id']]);

		if($thrown instanceof \FailAction) {
			return array_column($thrown->getFailWatch()->get(), 1);
		}

		return ($thrown instanceof \ReloadAction) ? [] : [$this->describeThrown($thrown)];

	}

	/** Un champ envoyé seul se juge sur les autres, lus en base. */
	public function testEachFieldAloneStopsAtTheAccountingBase(): void {

		foreach($this->eachAccounting() as $regime) {

			// Une durée fiscale plus longue : aucun dérogatoire, que l'API refuserait pour une autre raison
			$eAsset = $this->createResumed(['fiscalDuration' => 84], ['economicAmortization' => 10000.0, 'residualValue' => 500.0]);

			$this->assertEquals([], $this->put($eAsset, ['value' => 10500.0], $regime.'la valeur jusqu\'à la borne'), $regime.'la valeur jusqu\'à la borne');
			$this->assertEquals(['Asset::value.amortized'], $this->put($eAsset, ['value' => 10499.99], $regime.'la valeur'), $regime.'la valeur un centime dessous');
			$this->assertEquals(['Asset::economicAmortization.inconsistent'], $this->put($eAsset, ['economicAmortization' => 10000.01], $regime.'le cumul'), $regime.'le cumul un centime dessus');
			$this->assertEquals(['Asset::economicAmortization.inconsistent'], $this->put($eAsset, ['residualValue' => 500.01], $regime.'la résiduelle'), $regime.'la résiduelle un centime dessus');
			$this->assertEquals(['Asset::economicAmortization.inconsistent'], $this->put($eAsset, ['value' => 10499.99], $regime.'le corps entier', isWhole: TRUE), $regime.'le corps entier');

			// Sans résiduelle, qui rendrait un dérogatoire possible : l'API refuserait alors tout cumul changé
			$eAsset = $this->createResumed(['fiscalDuration' => 84], ['economicAmortization' => 10000.0]);

			$this->assertEquals([], $this->put($eAsset, ['value' => 9000.0, 'economicAmortization' => 8500.0], $regime.'ensemble'), $regime.'la valeur et le cumul baissent ensemble');

		}

	}

	/** 12 000 € dont 2 000 € de résiduelle, 10 000 € amortis et 2 000 € de dérogatoire : le bien est juste, et plein. */
	public function testTheExcessStopsAtTheWholeValue(): void {

		foreach($this->eachAccounting() as $regime) {

			foreach([
				'la résiduelle amortie au fiscal' => [['residualValue' => 2000.0], ['economicAmortization' => 10000.0, 'excessAmortization' => 2000.0]],
				'sans résiduelle' => [['fiscalDuration' => 48], ['economicAmortization' => 10000.0, 'excessAmortization' => 2000.0]],
				'une reprise du dérogatoire' => [['fiscalDuration' => 48], ['economicAmortization' => 10000.0, 'excessAmortization' => 2600.0, 'excessRecovery' => 600.0]],
				'un excédent réintégré' => [['fiscalDuration' => 48], ['economicAmortization' => 11000.0, 'excessAmortization' => 1500.0, 'reintegratedAmortization' => 500.0]],
			] as $name => [$values, $amounts]) {

				$label = $regime.$name;
				$eAsset = $this->createResumed($values, $amounts);

				$this->assertEquals([], $this->put($eAsset, ['value' => 12000.0], $label), $label.', la valeur jusqu\'à la borne');
				$this->assertEquals(['Asset::value.amortized'], $this->put($eAsset, ['value' => 11999.99], $label), $label.', un centime dessous');

				Asset::model()->whereId($eAsset['id'])->update(['value' => 12500.0]);

				$this->assertEquals([], $this->put($eAsset, ['value' => 12000.0], $label, isWhole: TRUE), $label.', le corps entier jusqu\'à la borne');
				$this->assertEquals([$values === ['residualValue' => 2000.0] ? 'Asset::economicAmortization.inconsistent' : 'Asset::economicAmortization.tooMuch'], $this->put($eAsset, ['value' => 11999.99], $label, isWhole: TRUE), $label.', le corps entier un centime dessous');

			}

		}

	}

	/** Le formulaire envoie le solde du dérogatoire : il remplace la dotation et la reprise enregistrées. */
	public function testTheScreenStopsAtTheSameBounds(): void {

		foreach($this->eachAccounting() as $regime) {

			$eAsset = $this->createResumed(['value' => 12000.0, 'residualValue' => 2000.0], ['economicAmortization' => 9000.0, 'excessAmortization' => 2500.0, 'excessRecovery' => 600.0]);

			$amounts = ['economicAmortization' => 10000.0, 'excessAmortization' => 2000.0];

			$this->assertEquals(['Asset::excessAmortization.tooMuch'], $this->save($eAsset, ['excessAmortization' => 2500.0] + $amounts), $regime.'un solde qui ne tient que par la reprise enregistrée');
			$this->assertEquals(['Asset::excessAmortization.tooMuch'], $this->save($eAsset, ['excessAmortization' => 2000.01] + $amounts), $regime.'le dérogatoire un centime dessus');
			$this->assertEquals(['Asset::economicAmortization.inconsistent'], $this->save($eAsset, ['economicAmortization' => 10000.01, 'excessAmortization' => 0.0]), $regime.'le cumul un centime dessus');
			$this->assertEquals([9000.0, 2500.0, 600.0], array_values(array_map(floatval(...), AssetLib::getById($eAsset['id'])->extracts(['economicAmortization', 'excessAmortization', 'excessRecovery']))), $regime.'refusé, rien ne change');

			$this->assertEquals([], $this->save($eAsset, $amounts), $regime.'les deux bornes atteintes');
			$this->assertEquals([10000.0, 2000.0, 0.0], array_values(array_map(floatval(...), AssetLib::getById($eAsset['id'])->extracts(['economicAmortization', 'excessAmortization', 'excessRecovery']))), $regime.'les montants enregistrés');

			$this->assertEquals(['Asset::excessAmortization.tooMuch'], $this->save($eAsset, ['value' => 11999.99, 'residualValue' => 1999.99] + $amounts), $regime.'la valeur un centime dessous');

		}

	}

	/** Une fiche déjà au-delà : tout s'y modifie, sauf ce qui l'éloigne encore de la borne. */
	public function testAnAssetAlreadyBeyondStaysEditable(): void {

		foreach($this->eachAccounting() as $regime) {

			$eAsset = $this->createResumed(['value' => 12000.0, 'fiscalDuration' => 84], ['economicAmortization' => 13000.0]);

			$this->assertEquals([], $this->put($eAsset, ['description' => 'Seule'], $regime.'la description'), $regime.'la description seule');
			$this->assertEquals([], $this->put($eAsset, ['description' => 'Entière'], $regime.'le corps entier', isWhole: TRUE), $regime.'le corps entier');
			$this->assertEquals([], $this->save($eAsset, ['description' => 'À l\'écran', 'excessAmortization' => 0.0]), $regime.'le formulaire');
			$this->assertEquals(['Asset::value.amortized'], $this->put($eAsset, ['value' => 11999.99], $regime.'la valeur'), $regime.'la valeur baisse encore');
			$this->assertEquals(['Asset::economicAmortization.inconsistent'], $this->put($eAsset, ['economicAmortization' => 13000.01], $regime.'le cumul'), $regime.'le cumul augmente encore');
			$this->assertEquals([], $this->put($eAsset, ['value' => 12000.01], $regime.'la valeur remonte'), $regime.'la valeur remonte');
			$this->assertEquals([], $this->put($eAsset, ['economicAmortization' => 12500.0], $regime.'le cumul baisse'), $regime.'le cumul baisse');

		}

	}

	/** Le fichier d'un cabinet donne les deux montants d'un coup. */
	public function testAnImportedFileStopsAtTheSameBounds(): void {

		foreach($this->eachAccounting() as $regime) {

			$eFinancialYear = $this->findFinancialYearByYear('2026');

			foreach([
				'au plus' => [2000.0, []],
				'un centime dessus' => [2000.01, ['Asset::excessAmortization.tooMuch']],
			] as $name => [$excessAmortization, $expected]) {

				$body = $this->getBody(['value' => 12000.0, 'residualValue' => 2000.0, 'economicAmortization' => 10000.0]);
				$fw = new \FailWatch();
				$codes = [];

				try {

					CsvLib::importAssets($eFinancialYear, [array_intersect_key($body, array_flip(['value', 'residualValue', 'economicMode', 'economicDuration', 'fiscalMode', 'fiscalDuration', 'economicAmortization', 'acquisitionDate', 'startDate', 'description'])) + [
						'excessAmortization' => $excessAmortization,
						'accountId' => \account\Account::model()->select('id')->whereClass('2154')->whereFinancialYear($eFinancialYear)->get()['id'],
						'account' => '2154',
					]]);

				} catch(\FailAction) {
					$codes = array_column($fw->get(), 1);
				}

				$this->assertEquals([$expected, ($expected === []) ? 1 : 0], [$codes, Asset::model()->whereDescription($body['description'])->count()], $regime.$name);

			}

		}

	}

	/** Un bien passé à « sans amortissement » garde son cumul en base si l'envoi ne le remet pas à 0. */
	public function testAnAssetWithoutAmortizationKeepsNoAmount(): void {

		foreach($this->eachAccounting() as $regime) {

			$eAsset = $this->createResumed(['fiscalDuration' => 84], ['economicAmortization' => 10000.0]);

			$modes = ['economicMode' => Asset::WITHOUT, 'fiscalMode' => Asset::WITHOUT, 'startDate' => $eAsset['startDate'], 'acquisitionDate' => $eAsset['acquisitionDate']];

			$this->assertEquals(['Asset::economicAmortization.notAllowed'], $this->put($eAsset, $modes, $regime.'le mode seul'), $regime.'le mode seul');
			$this->assertEquals([], $this->put($eAsset, $modes + ['economicAmortization' => 0.0], $regime.'avec le cumul à 0'), $regime.'avec le cumul à 0');

		}

	}

	/** Sans cumul, rien ne borne la valeur : au livre des recettes, qui n'en a jamais, elle baisse librement. */
	public function testEachRegimeLowersTheValueWithoutAmount(): void {

		$this->eachRegime(function(string $accountingMode, bool $hasVat) {

			$isCashReceipts = ($accountingMode === \financialYear\FinancialYear::CASH_RECEIPTS);
			$label = $this->setTenue($accountingMode, $hasVat, $isCashReceipts ? \financialYear\FinancialYear::CASH : \financialYear\FinancialYear::ACCRUAL);

			$response = $this->callApi('POST', 'asset', ['startDate' => '2026-02-01', 'acquisitionDate' => '2026-02-01', 'resumeDate' => NULL] + ($isCashReceipts ? ['accountLabel' => NULL, 'economicMode' => NULL, 'economicDuration' => NULL, 'fiscalMode' => NULL] : []) + $this->getBody());

			$this->assertEquals([201, $isCashReceipts ? Asset::WITHOUT : Asset::LINEAR], [$response['status'], $response['body']['economicMode'] ?? NULL], $label.json_encode($response['body'], JSON_UNESCAPED_UNICODE));
			$this->assertEquals([], $this->put(AssetLib::getById($response['body']['id']), ['value' => 0.01], $label), $label.'la valeur baisse');

		});

	}

}
?>
