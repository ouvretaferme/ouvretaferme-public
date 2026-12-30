<?php
namespace asset;

/**
 * Six champs d'une immobilisation répondaient 201 ou 200 en gardant une autre valeur que celle envoyée, que le compte,
 * le livre des recettes ou l'absence de TVA fixait à sa place. Chacun est maintenant refusé sous son nom, et `isExcess`,
 * que chaque écriture recalcule, n'est plus à envoyer.
 *
 * Un corps lu puis renvoyé passe et ne change rien, même quand la fiche porte ce que la structure n'admet plus. Quand
 * il change le compte ou la date dont une de ces valeurs dépend, elle se refuse comme une valeur neuve.
 *
 * Structure F1 du décor : 2024 et 2025 clos, 2026 et 2027 ouverts.
 *
 * Lancement : dev/test package=asset file=AssetReplacedApi
 */
class AssetReplacedApiTest extends \account\AccountingApiTest {

	const NOW = '2026-06-15 12:00:00';

	const DATE = '2026-03-02';
	const DATE_OTHER = '2026-04-07';

	// La structure devient redevable de la TVA entre ces deux dates et DATE
	const DATE_VAT_FROM = '2026-02-01';
	const DATE_BEFORE_VAT = '2026-01-12';
	const DATE_BEFORE_VAT_OTHER = '2026-01-20';

	const ACCOUNT = '2154';
	const LABEL = '21540000';
	const LABEL_SUB = '21540009';
	const ACCOUNT_OTHER = '2182';
	const ACCOUNT_PARENT = '215';
	const ACCOUNT_LAND = '211';
	const ACCOUNT_SECURITY = '261';
	const ACCOUNT_IN_PROGRESS = '23';
	const ACCOUNT_IN_PROGRESS_OTHER = '231';
	const ACCOUNT_GRANT = '131';

	const PROPERTIES = ['accountLabel', 'acquisitionDate', 'acquisitionVat', 'economicMode', 'fiscalDuration', 'fiscalMode'];

	public function setUp(): void {

		parent::setUp();

		$this->setClock(self::NOW);

		\user\ConnectionLib::setOnline((\api\ApiSetting::$devAccessTokenUser)($this->eStructure['id'])); // L'auteur d'une fiche importée ou saisie à l'écran

	}

	/** Le rollback défait la base, pas la mémoire : les réglages de la structure s'y gardent. */
	public function tearDown(): void {

		parent::tearDown();

		\structure\ConfigurationLib::forget($this->eStructure);

	}

	/** L'assujettissement se garde en mémoire, et l'exercice connecté est celui que l'API prend. */
	protected function setRegime(string $accountingMode, bool $hasVat): void {

		parent::setRegime($accountingMode, $hasVat);

		\structure\ConfigurationLib::forget($this->eStructure);
		\structure\StructureLib::loadAccountingApi(\structure\Structure::getConnected());

	}

	private static function isCashReceipts(string $accountingMode): bool {
		return ($accountingMode === \financialYear\FinancialYear::CASH_RECEIPTS);
	}

	/**
	 * Un corps que chaque tenue accepte : au livre des recettes, null là où la référence le demande. La TVA reste sans
	 * réponse, que chaque régime accepte.
	 */
	private function getBody(string $accountingMode, array $values = []): array {

		$isCashReceipts = self::isCashReceipts($accountingMode);

		return $values + [
			'accountNumber' => self::ACCOUNT,
			'accountLabel' => $isCashReceipts ? NULL : self::LABEL,
			'description' => 'TEST API valeur remplacée',
			'value' => 1200.0,
			'residualValue' => 0.0,
			'economicMode' => $isCashReceipts ? NULL : Asset::LINEAR,
			'economicDuration' => $isCashReceipts ? NULL : 60,
			'economicAmortization' => 0,
			'fiscalMode' => $isCashReceipts ? NULL : Asset::LINEAR,
			'fiscalDuration' => 60,
			'acquisitionDate' => self::DATE,
			'acquisitionVat' => NULL,
			'startDate' => self::DATE,
			'resumeDate' => NULL,
		];

	}

	/** Un compte sans amortissement : un terrain, ou une immobilisation en cours, qui n'a pas non plus de date. */
	private function getBodyWithout(string $accountingMode, string $accountNumber, array $values = []): array {

		$isCashReceipts = self::isCashReceipts($accountingMode);
		$isInProgress = ($accountNumber === self::ACCOUNT_IN_PROGRESS);

		// Le mode d'un terrain se choisit en comptabilité complète, où null est refusé
		$mode = ($isCashReceipts or $isInProgress) ? NULL : Asset::WITHOUT;
		$date = $isInProgress ? NULL : self::DATE;

		return $this->getBody($accountingMode, $values + [
			'accountNumber' => $accountNumber,
			'accountLabel' => $isCashReceipts ? NULL : \account\AccountLabelLib::pad($accountNumber),
			'economicMode' => $mode,
			'economicDuration' => NULL,
			'fiscalMode' => $mode,
			'fiscalDuration' => NULL,
			'acquisitionDate' => $date,
			'startDate' => $date,
		]);

	}

	private function post(array $body): array {
		return $this->callApi('POST', 'asset', $body);
	}

	private function put(int $id, array $body): array {

		unset($body['resumeDate']);

		return $this->callApi('PUT', 'asset/{id}', $body, ['id' => $id]);

	}

	private function read(int $id): array {

		$response = $this->callApi('GET', 'asset/{id}', get: ['id' => $id]);

		$this->assertEquals(200, $response['status'], 'la fiche se lit');

		return $response['body'];

	}

	/** La fiche créée, dont le corps relu est rendu. */
	private function create(array $body, string $label): array {

		$response = $this->post($body);

		$this->assertEquals(201, $response['status'], $label.' : '.json_encode($response['body'], JSON_UNESCAPED_UNICODE));

		return $this->read($response['body']['id']);

	}

	/** Un seul refus, sous le nom du champ, avec sa phrase. */
	private function assertUnavailable(string $property, string $phrase, array $response, string $label): void {

		$this->assertEquals([400, ['Asset::'.$property.'.unavailable']], [$response['status'], array_column($response['body'], 'code')], $label.' : '.json_encode($response['body'], JSON_UNESCAPED_UNICODE));

		$message = $response['body'][0]['message'] ?? '';

		$this->assertTrue(str_contains($message, $phrase) and str_ends_with($message, 'Envoyez null.'), $label.', la phrase est celle du cas : '.$message);

	}

	/**
	 * Ce que chaque régime fixe : le champ, le compte, la valeur envoyée, ce que la phrase dit, la valeur que null
	 * donne. Les autres régimes gardent la valeur envoyée.
	 */
	private function getReplaced(string $accountingMode, bool $hasVat): array {

		$isCashReceipts = self::isCashReceipts($accountingMode);

		return [
			...($isCashReceipts ? [
				['accountLabel', self::ACCOUNT, self::LABEL_SUB, 'autre numéro de compte', self::LABEL],
				['economicMode', self::ACCOUNT, Asset::LINEAR, 'Au livre des recettes', Asset::WITHOUT],
				['economicMode', self::ACCOUNT_LAND, Asset::DEGRESSIVE, 'Au livre des recettes', Asset::WITHOUT],
				['fiscalMode', self::ACCOUNT, Asset::DEGRESSIVE, 'fiscal est linéaire', Asset::LINEAR],
				['fiscalMode', self::ACCOUNT, Asset::WITHOUT, 'fiscal est linéaire', Asset::LINEAR],
				['fiscalMode', self::ACCOUNT_LAND, Asset::LINEAR, 'de ce compte', Asset::WITHOUT],
				['fiscalDuration', self::ACCOUNT_LAND, 60, 'de ce compte', NULL],
			] : [
				['acquisitionDate', self::ACCOUNT_IN_PROGRESS, self::DATE, 'en cours', NULL],
				['economicMode', self::ACCOUNT_IN_PROGRESS, Asset::LINEAR, 'en cours', Asset::WITHOUT],
				['fiscalMode', self::ACCOUNT_IN_PROGRESS, Asset::DEGRESSIVE, 'de ce compte', Asset::WITHOUT],
			]),
			...($hasVat ? [] : [
				['acquisitionVat', self::ACCOUNT, TRUE, 'déduite à l\'achat', FALSE],
			]),
		];

	}

	private function getBodyOf(string $accountingMode, string $accountNumber, array $values = []): array {
		return ($accountNumber === self::ACCOUNT) ? $this->getBody($accountingMode, $values) : $this->getBodyWithout($accountingMode, $accountNumber, $values);
	}

	public function testEachRegimeCreateRefusesWhatItReplaced(): void {

		$this->eachRegime(function(string $accountingMode, bool $hasVat) {

			$this->setRegime($accountingMode, $hasVat);

			foreach($this->getReplaced($accountingMode, $hasVat) as [$property, $accountNumber, $value, $phrase, $valueNull]) {

				$label = self::getRegimeLabel($accountingMode, $hasVat).$property.' à '.json_encode($value).' sur '.$accountNumber;
				$assets = Asset::model()->count();

				$this->assertUnavailable($property, $phrase, $this->post($this->getBodyOf($accountingMode, $accountNumber, [$property => $value])), $label);
				$this->assertEquals($assets, Asset::model()->count(), $label.', aucune fiche créée');

				$created = $this->create($this->getBodyOf($accountingMode, $accountNumber, [$property => NULL]), $label.', null que la phrase conseille');

				$this->assertEquals($valueNull, $created[$property], $label.', la valeur que null donne');

			}

		});

	}

	/** Une valeur que le régime n'écarte pas s'enregistre, et celle qu'il écrirait de lui-même passe. */
	public function testEachRegimeCreateKeepsTheOthers(): void {

		$this->eachRegime(function(string $accountingMode, bool $hasVat) {

			$this->setRegime($accountingMode, $hasVat);

			$regime = self::getRegimeLabel($accountingMode, $hasVat);

			// Le compte, la valeur envoyée, la valeur relue
			$kept = self::isCashReceipts($accountingMode) ? [
				['accountLabel', self::ACCOUNT, self::ACCOUNT, self::LABEL],
				['accountLabel', self::ACCOUNT, self::LABEL, self::LABEL],
				['economicMode', self::ACCOUNT, Asset::WITHOUT, Asset::WITHOUT],
				['fiscalMode', self::ACCOUNT, Asset::LINEAR, Asset::LINEAR],
				['fiscalMode', self::ACCOUNT_LAND, Asset::WITHOUT, Asset::WITHOUT],
				['fiscalDuration', self::ACCOUNT_LAND, 0, NULL],
			] : [
				['accountLabel', self::ACCOUNT, self::ACCOUNT, self::LABEL],
				['accountLabel', self::ACCOUNT, self::LABEL_SUB, self::LABEL_SUB],
				['economicMode', self::ACCOUNT, Asset::DEGRESSIVE, Asset::DEGRESSIVE],
				['fiscalMode', self::ACCOUNT, Asset::DEGRESSIVE, Asset::DEGRESSIVE],
				['fiscalMode', self::ACCOUNT, Asset::WITHOUT, Asset::WITHOUT],
				['fiscalDuration', self::ACCOUNT_LAND, 60, 60],
				['economicMode', self::ACCOUNT_IN_PROGRESS, Asset::WITHOUT, Asset::WITHOUT],
				['fiscalMode', self::ACCOUNT_IN_PROGRESS, Asset::WITHOUT, Asset::WITHOUT],
			];

			$kept[] = ['acquisitionVat', self::ACCOUNT, FALSE, FALSE];

			if($hasVat) {
				$kept[] = ['acquisitionVat', self::ACCOUNT, TRUE, TRUE];
			}

			foreach($kept as [$property, $accountNumber, $value, $valueRead]) {

				$label = $regime.$property.' à '.json_encode($value).' sur '.$accountNumber;

				$this->assertEquals($valueRead, $this->create($this->getBodyOf($accountingMode, $accountNumber, [$property => $value]), $label)[$property], $label);

			}

		});

	}

	/** Un compte refusé est la seule cause : le mode et la durée, qui s'en déduisent au livre, ne se jugent pas. */
	public function testEachRegimeARefusedAccountIsTheOnlyCause(): void {

		$this->eachRegime(function(string $accountingMode, bool $hasVat) {

			$this->setRegime($accountingMode, $hasVat);

			$isCashReceipts = self::isCashReceipts($accountingMode);

			$codes = fn(string $accountNumber) => array_column($this->post($this->getBody($accountingMode, [
				'accountNumber' => $accountNumber,
				'accountLabel' => $isCashReceipts ? NULL : \account\AccountLabelLib::pad($accountNumber),
				'fiscalMode' => Asset::LINEAR,
			]))['body'], 'code');

			$this->assertEquals(
				$isCashReceipts ? ['Asset::accountNumber.asset'] : ['Asset::accountNumber.asset', 'Asset::accountLabel.class'],
				$codes('6061'),
				self::getRegimeLabel($accountingMode, $hasVat).'un compte de charge'
			);

			if($isCashReceipts) {
				$this->assertEquals(['Asset::accountNumber.cashReceipts'], $codes(self::ACCOUNT_IN_PROGRESS), self::getRegimeLabel($accountingMode, $hasVat).'une immobilisation en cours');
			}

		});

	}

	/** Une modification complète, compte avant date : celle d'une immobilisation en cours n'était ni vidée ni refusée. */
	public function testEachRegimeUpdateRefusesWhatItReplaced(): void {

		$this->eachRegime(function(string $accountingMode, bool $hasVat) {

			$this->setRegime($accountingMode, $hasVat);

			foreach($this->getReplaced($accountingMode, $hasVat) as [$property, $accountNumber, $value, $phrase, $valueNull]) {

				$label = self::getRegimeLabel($accountingMode, $hasVat).$property.' à '.json_encode($value).' sur '.$accountNumber;
				$body = $this->getBodyOf($accountingMode, $accountNumber);
				$read = $this->create($body, $label);

				$this->assertUnavailable($property, $phrase, $this->put($read['id'], [$property => $value, 'description' => 'Refusée'] + $body), $label);
				$this->assertEquals($read, $this->read($read['id']), $label.', la fiche reste telle quelle');

				$response = $this->put($read['id'], [$property => NULL, 'description' => 'Modifiée'] + $body);

				$this->assertEquals([200, 'Modifiée', $valueNull], [$response['status'], $response['body']['description'] ?? NULL, $response['body'][$property] ?? NULL], $label.', null que la phrase conseille : '.json_encode($response['body'], JSON_UNESCAPED_UNICODE));

			}

		});

	}

	/** Le numéro envoyé sans le compte répondait 200 sans rien écrire. */
	public function testTheLabelAloneIsJudgedOnTheAssetAccount(): void {

		$this->eachRegime(function(string $accountingMode, bool $hasVat) {

			$this->setRegime($accountingMode, $hasVat);

			$label = self::getRegimeLabel($accountingMode, $hasVat);
			$id = $this->create($this->getBody($accountingMode), $label)['id'];

			$put = fn(?string $accountLabel) => $this->put($id, ['properties' => ['accountLabel'], 'accountLabel' => $accountLabel]);

			if(self::isCashReceipts($accountingMode)) {

				$this->assertUnavailable('accountLabel', 'autre numéro de compte', $put(self::LABEL_SUB), $label.'le numéro seul');
				$this->assertEquals([200, self::LABEL], [$put(NULL)['status'], $this->read($id)['accountLabel']], $label.'null seul');

			} else {
				$this->assertEquals([200, self::LABEL_SUB], [$put(self::LABEL_SUB)['status'], $this->read($id)['accountLabel']], $label.'le numéro seul s\'enregistre');
			}

		});

	}

	/**
	 * Les fiches tenues au réel par une structure redevable, relues dans chaque régime. L'étape de construction les
	 * aurait réécrites derrière un 200 : le dégressif en linéaire, l'amortissement économique retiré, le sous-compte et
	 * la TVA déduite perdus. Le même corps renvoyé trois fois passe, et la fiche ne bouge pas.
	 *
	 * Seule une TVA sans réponse change encore : hors de la TVA, la réponse est non, et null, que la phrase conseille,
	 * la donne (`testEachRegimeUpdateRefusesWhatItReplaced()`).
	 */
	public function testEachRegimeTheReadBodyChangesNothing(): void {

		$accounting = \financialYear\FinancialYear::ACCOUNTING;

		$bodies = [
			'dégressif' => $this->getBody($accounting, ['accountLabel' => self::LABEL_SUB, 'economicMode' => Asset::DEGRESSIVE, 'fiscalMode' => Asset::DEGRESSIVE, 'acquisitionVat' => TRUE]),
			'dégressif fiscal seul' => $this->getBody($accounting, ['fiscalMode' => Asset::DEGRESSIVE, 'acquisitionVat' => FALSE]),
			'linéaire, avec valeur résiduelle' => $this->getBody($accounting, ['residualValue' => 200.0, 'economicDuration' => 84, 'acquisitionVat' => FALSE]),
			'repris' => $this->getBody($accounting, ['acquisitionDate' => '2025-03-03', 'startDate' => '2025-03-03', 'resumeDate' => '2026-01-01', 'acquisitionVat' => TRUE]),
			'terrain qui porte une durée' => $this->getBodyWithout($accounting, self::ACCOUNT_LAND, ['fiscalDuration' => 60, 'acquisitionVat' => FALSE]),
			'terrain à la durée nulle' => $this->getBodyWithout($accounting, self::ACCOUNT_LAND, ['fiscalDuration' => 0, 'economicDuration' => 0, 'acquisitionVat' => FALSE]),
		];

		$this->eachRegime(function(string $accountingMode, bool $hasVat) use($accounting, $bodies) {

			foreach($bodies as $name => $body) {

				$label = self::getRegimeLabel($accountingMode, $hasVat).$name;

				$this->setRegime($accounting, TRUE);
				$id = $this->create($body, $label)['id'];

				$this->setRegime($accountingMode, $hasVat);
				$read = $this->read($id);

				foreach([1, 2, 3] as $sending) {

					$response = $this->put($id, $read);

					$this->assertEquals(200, $response['status'], $label.', envoi '.$sending.' : '.json_encode($response['body'], JSON_UNESCAPED_UNICODE));
					$this->assertEquals($read, $this->read($id), $label.', envoi '.$sending.', la fiche ne change pas');

				}

			}

		});

	}

	/**
	 * Une immobilisation en cours modifiée avant ce refus a pu garder une date : relue, elle passe et reste. Une autre
	 * date est refusée, un autre compte 23 ne change rien, et le bien fini garde la date qui est alors la sienne.
	 */
	public function testTheStoredDateOfAnAssetInProgressStays(): void {

		$accounting = \financialYear\FinancialYear::ACCOUNTING;

		foreach([TRUE, FALSE] as $hasVat) {

			$this->setRegime($accounting, $hasVat);

			$label = self::getRegimeLabel($accounting, $hasVat);
			$id = $this->create($this->getBodyWithout($accounting, self::ACCOUNT_IN_PROGRESS, ['acquisitionVat' => FALSE]), $label)['id'];

			// Sans build() : il vide cette date, que seule une fiche enregistrée avant lui porte encore
			Asset::model()->update(new Asset(['id' => $id]), ['acquisitionDate' => self::DATE, 'startDate' => self::DATE]);

			$read = $this->read($id);

			foreach([1, 2, 3] as $sending) {

				$response = $this->put($id, $read);

				$this->assertEquals(200, $response['status'], $label.'envoi '.$sending.' : '.json_encode($response['body'], JSON_UNESCAPED_UNICODE));
				$this->assertEquals($read, $this->read($id), $label.'envoi '.$sending.', la fiche ne change pas');

			}

			$this->assertUnavailable('acquisitionDate', 'en cours', $this->put($id, ['acquisitionDate' => self::DATE_OTHER, 'startDate' => self::DATE_OTHER] + $read), $label.'une autre date');

			$this->assertChange($read, self::getAccountChange(self::ACCOUNT_IN_PROGRESS_OTHER), [], ['acquisitionDate' => self::DATE], $label.'un autre compte 23');
			$this->assertChange($this->read($id), self::getAccountChange(self::ACCOUNT), [], ['acquisitionDate' => self::DATE], $label.'un bien fini');

		}

	}

	/** Le compte et son numéro, tels que la comptabilité complète les demande ensemble. */
	private static function getAccountChange(string $accountNumber): array {
		return ['accountNumber' => $accountNumber, 'accountLabel' => \account\AccountLabelLib::pad($accountNumber)];
	}

	/**
	 * Le corps relu où une seule chose change. Les champs nommés sont refusés, tous en une réponse, et la fiche ne bouge
	 * pas. Le même corps passe avec null à leur place, et la fiche porte les valeurs attendues.
	 */
	private function assertChange(array $read, array $change, array $properties, array $expected, string $label): void {

		if($properties !== []) {

			$response = $this->put($read['id'], $change + $read);

			$this->assertEquals(
				[400, array_map(fn(string $property) => 'Asset::'.$property.'.unavailable', $properties)],
				[$response['status'], array_column($response['body'], 'code')],
				$label.', les champs nommés : '.json_encode($response['body'], JSON_UNESCAPED_UNICODE)
			);

			foreach($response['body'] as $fail) {
				$this->assertTrue(str_ends_with($fail['message'] ?? '', 'Envoyez null.'), $label.', la phrase dit quoi envoyer : '.json_encode($fail, JSON_UNESCAPED_UNICODE));
			}

			$this->assertEquals($read, $this->read($read['id']), $label.', la fiche reste telle quelle');

		}

		$response = $this->put($read['id'], array_fill_keys($properties, NULL) + $change + $read);

		$this->assertEquals(200, $response['status'], $label.', null aux champs nommés : '.json_encode($response['body'], JSON_UNESCAPED_UNICODE));

		$written = array_intersect_key($this->read($read['id']), $expected);

		ksort($written);
		ksort($expected);

		$this->assertEquals($expected, $written, $label.', les valeurs écrites');

	}

	/**
	 * Au livre, une fiche tenue au réel qui change de compte. Le numéro suit le compte. Les modes et la durée tiennent à
	 * ce que le bien s'amortisse ou non : ils restent entre deux biens qui s'amortissent, et entre un terrain et un titre.
	 */
	public function testTheAccountBoundsWhatTheCashReceiptsBookKeeps(): void {

		$accounting = \financialYear\FinancialYear::ACCOUNTING;
		$modes = ['economicMode' => Asset::DEGRESSIVE, 'fiscalMode' => Asset::DEGRESSIVE];
		$without = ['economicMode' => Asset::WITHOUT, 'fiscalMode' => Asset::WITHOUT];

		$bodies = [
			'dégressif' => $this->getBody($accounting, ['accountLabel' => self::LABEL_SUB] + $modes),
			'compte court' => $this->getBody($accounting, ['accountNumber' => self::ACCOUNT_PARENT, 'accountLabel' => self::LABEL_SUB] + $modes),
			'terrain' => $this->getBodyWithout($accounting, self::ACCOUNT_LAND, ['fiscalDuration' => 60]),
			'terrain à la durée nulle' => $this->getBodyWithout($accounting, self::ACCOUNT_LAND, ['fiscalDuration' => 0]),
			'sans plan fiscal' => $this->getBody($accounting, ['fiscalMode' => Asset::WITHOUT, 'fiscalDuration' => 0]),
		];

		// La fiche, le nouveau compte, les champs refusés, les valeurs écrites avec null à leur place
		$changes = [
			['dégressif', self::ACCOUNT_OTHER, ['accountLabel'], ['accountLabel' => '21820000', 'fiscalDuration' => 60] + $modes],
			['dégressif', self::ACCOUNT_PARENT, ['accountLabel'], ['accountLabel' => '21500000', 'fiscalDuration' => 60] + $modes],
			['compte court', self::ACCOUNT, ['accountLabel'], ['accountLabel' => self::LABEL, 'fiscalDuration' => 60] + $modes],
			['dégressif', self::ACCOUNT_LAND, ['accountLabel', 'economicMode', 'fiscalMode', 'fiscalDuration'], ['accountLabel' => '21100000', 'fiscalDuration' => NULL] + $without],
			['terrain', self::ACCOUNT, ['accountLabel', 'fiscalMode'], ['accountLabel' => self::LABEL, 'economicMode' => Asset::WITHOUT, 'fiscalMode' => Asset::LINEAR, 'fiscalDuration' => 60]],
			['terrain', self::ACCOUNT_SECURITY, ['accountLabel'], ['accountLabel' => '26100000', 'fiscalDuration' => 60] + $without],
			['terrain à la durée nulle', self::ACCOUNT_SECURITY, ['accountLabel'], ['accountLabel' => '26100000', 'fiscalDuration' => 0] + $without],
			// Une durée à zéro n'en est pas une : elle devient null sans être nommée
			['sans plan fiscal', self::ACCOUNT_LAND, ['accountLabel', 'economicMode'], ['accountLabel' => '21100000', 'fiscalDuration' => NULL] + $without],
		];

		foreach([TRUE, FALSE] as $hasVat) {

			foreach($changes as [$name, $accountNumber, $properties, $expected]) {

				$label = self::getRegimeLabel(\financialYear\FinancialYear::CASH_RECEIPTS, $hasVat).$name.' vers '.$accountNumber;

				$this->setRegime($accounting, TRUE);
				$id = $this->create($bodies[$name], $label)['id'];

				$this->setRegime(\financialYear\FinancialYear::CASH_RECEIPTS, $hasVat);
				$this->assertChange($this->read($id), ['accountNumber' => $accountNumber], $properties, $expected, $label);

			}

			// Un bien qui s'amortit doit sa durée au livre, qu'un terrain n'avait pas
			$label = self::getRegimeLabel(\financialYear\FinancialYear::CASH_RECEIPTS, $hasVat).'terrain sans durée';
			$read = $this->create($this->getBodyWithout(\financialYear\FinancialYear::CASH_RECEIPTS, self::ACCOUNT_LAND), $label);
			$change = ['accountNumber' => self::ACCOUNT, 'accountLabel' => NULL, 'fiscalMode' => NULL];

			$response = $this->put($read['id'], $change + $read);

			$this->assertEquals([400, ['Asset::fiscalDuration.missing']], [$response['status'], array_column($response['body'], 'code')], $label.', elle est due');
			$this->assertChange($read, ['fiscalDuration' => 60] + $change, [], ['fiscalMode' => Asset::LINEAR, 'fiscalDuration' => 60], $label.', donnée');

			// La durée envoyée seule se juge sur le compte de la fiche
			$id = $this->create($this->getBodyWithout(\financialYear\FinancialYear::CASH_RECEIPTS, self::ACCOUNT_LAND), $label)['id'];

			$this->assertUnavailable('fiscalDuration', 'de ce compte', $this->put($id, ['properties' => ['fiscalDuration'], 'fiscalDuration' => 60]), $label.', envoyée seule');

		}

	}

	/**
	 * Au livre, un mode fiscal enregistré qui contredit le compte s'aligne sur lui sans refus, la fiche relue inchangée :
	 * sans mode, la plus-value perdrait les amortissements réputés du bien.
	 */
	public function testTheStoredFiscalModeFollowsTheAccount(): void {

		$accounting = \financialYear\FinancialYear::ACCOUNTING;

		foreach([TRUE, FALSE] as $hasVat) {

			$label = self::getRegimeLabel(\financialYear\FinancialYear::CASH_RECEIPTS, $hasVat);

			$this->setRegime($accounting, TRUE);

			$id = $this->create($this->getBody($accounting, ['fiscalMode' => Asset::WITHOUT]), $label)['id'];
			$idLand = $this->create($this->getBodyWithout($accounting, self::ACCOUNT_LAND, ['fiscalDuration' => 60]), $label)['id'];

			// Sans build() : il refuse un mode sur un terrain, que seule une fiche enregistrée avant ce refus porte encore
			Asset::model()->update(new Asset(['id' => $idLand]), ['fiscalMode' => Asset::LINEAR]);

			$this->setRegime(\financialYear\FinancialYear::CASH_RECEIPTS, $hasVat);

			$this->assertChange($this->read($id), [], [], ['economicMode' => Asset::LINEAR, 'fiscalMode' => Asset::LINEAR, 'fiscalDuration' => 60], $label.'un bien sans mode fiscal');
			$this->assertChange($this->read($idLand), [], [], ['economicMode' => Asset::WITHOUT, 'fiscalMode' => Asset::WITHOUT, 'fiscalDuration' => 60], $label.'un terrain en linéaire');

		}

	}

	/** Le livre des recettes refuse le compte 23, mais une fiche tenue au réel peut encore l'y porter. */
	public function testAnAssetInProgressInTheCashReceiptsBook(): void {

		foreach([TRUE, FALSE] as $hasVat) {

			$label = self::getRegimeLabel(\financialYear\FinancialYear::CASH_RECEIPTS, $hasVat);

			$this->setRegime(\financialYear\FinancialYear::ACCOUNTING, TRUE);
			$id = $this->create($this->getBodyWithout(\financialYear\FinancialYear::ACCOUNTING, self::ACCOUNT_IN_PROGRESS), $label)['id'];

			$this->setRegime(\financialYear\FinancialYear::CASH_RECEIPTS, $hasVat);

			// Ces quatre champs se modifient ensemble, sans le compte
			$body = ['properties' => ['acquisitionDate', 'economicMode', 'fiscalMode', 'startDate'], 'acquisitionDate' => NULL, 'economicMode' => Asset::WITHOUT, 'fiscalMode' => Asset::WITHOUT, 'startDate' => NULL];

			$response = $this->put($id, $body);

			$this->assertEquals([200, Asset::WITHOUT], [$response['status'], $response['body']['fiscalMode'] ?? NULL], $label.'sans mode fiscal : '.json_encode($response['body'], JSON_UNESCAPED_UNICODE));

			$this->assertUnavailable('fiscalMode', 'de ce compte', $this->put($id, ['fiscalMode' => Asset::LINEAR] + $body), $label.'un mode');
			$this->assertUnavailable('fiscalDuration', 'de ce compte', $this->put($id, ['properties' => ['fiscalDuration'], 'fiscalDuration' => 60]), $label.'une durée');

		}

	}

	/**
	 * Une immobilisation en cours, saisie en comptabilité complète, garde son compte 23 au livre des recettes, qui ne l'y
	 * admettrait plus. Sa valeur, sa date ou son numéro changés le font rejuger.
	 */
	public function testEachRegimeAStoredAccountInProgressIsAccepted(): void {

		$this->eachRegime(function(string $accountingMode, bool $hasVat) {

			$label = self::getRegimeLabel($accountingMode, $hasVat);

			$this->setRegime(\financialYear\FinancialYear::ACCOUNTING, $hasVat);

			$read = $this->create($this->getBodyWithout(\financialYear\FinancialYear::ACCOUNTING, self::ACCOUNT_IN_PROGRESS), $label);

			$this->setRegime($accountingMode, $hasVat);

			$response = $this->put($read['id'], $read);

			$this->assertEquals([200, $read], [$response['status'], $this->read($read['id'])], $label.'telle que lue : '.json_encode($response['body'], JSON_UNESCAPED_UNICODE));

			$response = $this->put($read['id'], ['description' => 'Serre en montage'] + $read);

			$this->assertEquals([200, array_replace($read, ['description' => 'Serre en montage'])], [$response['status'], $this->read($read['id'])], $label.'un autre libellé : '.json_encode($response['body'], JSON_UNESCAPED_UNICODE));

			$read = $this->read($read['id']);

			foreach([
				'valeur' => ['value' => 1500.0],
				'numéro' => ['accountLabel' => '23100000'],
				'compte' => ['accountNumber' => self::ACCOUNT_IN_PROGRESS_OTHER, 'accountLabel' => '23100000'],
				'date d\'acquisition' => ['acquisitionDate' => self::DATE],
			] as $case => $changes) {

				$response = $this->put($read['id'], $changes + $read);

				if(self::isCashReceipts($accountingMode)) {
					$this->assertTrue($response['status'] === 400 and in_array('Asset::accountNumber.cashReceipts', array_column($response['body'], 'code'), TRUE), $label.$case.' : '.json_encode($response['body'], JSON_UNESCAPED_UNICODE));
					$this->assertEquals($read, $this->read($read['id']), $label.$case.', la fiche ne change pas');
				} else {
					$this->assertFalse(in_array('Asset::accountNumber.cashReceipts', array_column($response['body'], 'code'), TRUE), $label.$case.', aucun refus de ce compte');
					Asset::model()->update(new Asset(['id' => $read['id']]), ['value' => $read['value'], 'accountNumber' => $read['accountNumber'], 'accountLabel' => $read['accountLabel']]);
				}

			}

		});

	}

	/** Une subvention saisie en comptabilité complète garde son compte au livre des recettes, comme une immobilisation en cours. */
	public function testEachRegimeAStoredGrantIsAccepted(): void {

		$this->eachRegime(function(string $accountingMode, bool $hasVat) {

			$label = self::getRegimeLabel($accountingMode, $hasVat);

			$this->setRegime(\financialYear\FinancialYear::ACCOUNTING, $hasVat);

			$read = $this->create($this->getBody(\financialYear\FinancialYear::ACCOUNTING, ['accountNumber' => self::ACCOUNT_GRANT, 'accountLabel' => '13100000', 'acquisitionVat' => FALSE, 'fiscalMode' => Asset::WITHOUT, 'fiscalDuration' => NULL]), $label);

			$this->setRegime($accountingMode, $hasVat);

			foreach([[], ['description' => 'Subvention de la serre']] as $changes) {

				$response = $this->put($read['id'], $changes + $read);

				$this->assertEquals([200, array_replace($read, $changes)], [$response['status'], $this->read($read['id'])], $label.json_encode($changes).' : '.json_encode($response['body'], JSON_UNESCAPED_UNICODE));

			}

			$read = $this->read($read['id']);

			foreach([
				'valeur' => ['value' => 1500.0],
				'numéro' => ['accountLabel' => '13110000'],
				'date' => ['acquisitionDate' => self::DATE_OTHER, 'startDate' => self::DATE_OTHER],
			] as $case => $changes) {

				$codes = array_column((array)$this->put($read['id'], $changes + $read)['body'], 'code');

				$this->assertEquals(self::isCashReceipts($accountingMode), in_array('Asset::accountNumber.grant', $codes, TRUE), $label.$case.' : '.json_encode($codes));

				if(self::isCashReceipts($accountingMode)) {
					$this->assertEquals($read, $this->read($read['id']), $label.$case.', la fiche ne change pas');
				}

			}

		});

	}

	/** La réponse à la TVA déduite reste à la même date d'acquisition, « Je ne sais pas » compris, même si la structure n'était pas redevable. */
	public function testEachRegimeAStoredVatAnswerIsKept(): void {

		$this->eachRegime(function(string $accountingMode, bool $hasVat) {

			$label = self::getRegimeLabel($accountingMode, $hasVat);

			foreach([TRUE, FALSE, NULL] as $acquisitionVat) {

				$this->setRegime($accountingMode, TRUE);
				$read = $this->create($this->getBody($accountingMode, ['acquisitionVat' => $acquisitionVat]), $label);

				$this->setRegime($accountingMode, $hasVat);

				$response = $this->put($read['id'], ['description' => 'Modifiée'] + $read);

				$this->assertEquals([200, $acquisitionVat], [$response['status'], $this->read($read['id'])['acquisitionVat']], $label.json_encode($acquisitionVat).' : '.json_encode($response['body'], JSON_UNESCAPED_UNICODE));

			}

		});

	}

	/**
	 * Une fin de plan qui ne suit plus la durée reste tant que la mise en service, la durée et le mode ne changent pas, par
	 * l'API comme par la page. Celle qui manque se complète.
	 */
	public function testEachRegimeAStoredEndDateIsKept(): void {

		$this->eachRegime(function(string $accountingMode, bool $hasVat) {

			$this->setRegime(\financialYear\FinancialYear::ACCOUNTING, $hasVat);

			$label = self::getRegimeLabel($accountingMode, $hasVat);
			$endDate = fn(int $id): ?string => AssetLib::getById($id)['endDate'];

			$read = $this->create($this->getBody(\financialYear\FinancialYear::ACCOUNTING), $label);

			$this->assertEquals('2031-03-01', $endDate($read['id']), $label.'la fin du plan de 60 mois');

			foreach([
				'enregistrée' => ['2030-12-31', ['description' => 'Modifiée'], '2030-12-31'],
				'absente' => [NULL, ['description' => 'Modifiée'], '2031-03-01'],
				'mise en service' => ['2030-12-31', ['startDate' => self::DATE_OTHER], '2031-04-06'],
				'durée' => ['2030-12-31', ['economicDuration' => 48], '2030-03-01'],
				'mode' => ['2030-12-31', ['economicMode' => Asset::DEGRESSIVE], '2031-03-01'],
			] as $case => [$stored, $changes, $expected]) {

				$this->setRegime(\financialYear\FinancialYear::ACCOUNTING, $hasVat);

				$read = $this->create($this->getBody(\financialYear\FinancialYear::ACCOUNTING), $label);
				Asset::model()->update(new Asset(['id' => $read['id']]), ['endDate' => $stored]);
				$read = $this->read($read['id']);

				if(self::isCashReceipts($accountingMode) and $case !== 'enregistrée') {
					continue; // Le livre des recettes n'a ni mode ni durée comptables à changer
				}

				$this->setRegime($accountingMode, $hasVat);

				$response = $this->put($read['id'], $changes + $read);

				$this->assertEquals([200, $expected], [$response['status'], $endDate($read['id'])], $label.$case.' : '.json_encode($response['body'], JSON_UNESCAPED_UNICODE));

			}

		});

	}

	/** En comptabilité complète, une fiche qui devient une immobilisation en cours : la date et les deux modes sont nommés. */
	public function testAnAssetThatBecomesInProgress(): void {

		$accounting = \financialYear\FinancialYear::ACCOUNTING;
		$expected = ['acquisitionDate' => NULL, 'economicMode' => Asset::WITHOUT, 'fiscalMode' => Asset::WITHOUT, 'fiscalDuration' => 60];

		foreach([TRUE, FALSE] as $hasVat) {

			$this->setRegime($accounting, $hasVat);

			$label = self::getRegimeLabel($accounting, $hasVat);
			$change = self::getAccountChange(self::ACCOUNT_IN_PROGRESS);

			$this->assertChange($this->create($this->getBody($accounting), $label), $change, ['acquisitionDate', 'economicMode', 'fiscalMode'], $expected, $label.'un bien amorti');
			$this->assertChange($this->create($this->getBodyWithout($accounting, self::ACCOUNT_LAND, ['fiscalDuration' => 60]), $label), $change, ['acquisitionDate'], $expected, $label.'un terrain');

		}

	}

	/**
	 * La TVA déduite à l'achat tient à la date d'acquisition : déplacée là où la structure n'était pas redevable, elle ne
	 * peut plus avoir été déduite. Une date où elle l'était, ou un autre compte, la garde.
	 */
	public function testTheAcquisitionDateBoundsTheDeductedVat(): void {

		foreach([\financialYear\FinancialYear::ACCOUNTING, \financialYear\FinancialYear::CASH_RECEIPTS] as $accountingMode) {

			$body = $this->getBody($accountingMode, ['acquisitionVat' => TRUE]);

			// La date de la fiche, la date envoyée, les champs refusés, la TVA écrite avec null à leur place
			$changes = [
				[self::DATE, self::DATE_BEFORE_VAT, ['acquisitionVat'], FALSE],
				[self::DATE_BEFORE_VAT, self::DATE_BEFORE_VAT_OTHER, ['acquisitionVat'], FALSE],
				[self::DATE_BEFORE_VAT, self::DATE, [], TRUE],
				[self::DATE_BEFORE_VAT, self::DATE_BEFORE_VAT, [], TRUE],
				[self::DATE, self::DATE_OTHER, [], TRUE],
			];

			foreach($changes as [$dateBefore, $date, $properties, $acquisitionVat]) {

				$label = $accountingMode.', du '.$dateBefore.' au '.$date;

				// Saisie quand la structure était redevable à toutes ces dates, avant de corriger son historique
				$this->setRegime($accountingMode, TRUE);
				$id = $this->create(['acquisitionDate' => $dateBefore, 'startDate' => $dateBefore] + $body, $label)['id'];

				$this->setVatFrom(self::DATE_VAT_FROM);
				$this->assertChange($this->read($id), ['acquisitionDate' => $date, 'startDate' => $date], $properties, ['acquisitionDate' => $date, 'acquisitionVat' => $acquisitionVat], $label);
				$this->deleteVatHistory();

			}

			$this->setRegime($accountingMode, TRUE);
			$id = $this->create($body, $accountingMode)['id'];

			$this->setRegime($accountingMode, FALSE);

			$change = ['accountNumber' => self::ACCOUNT_OTHER, 'accountLabel' => self::isCashReceipts($accountingMode) ? NULL : '21820000'];

			$this->assertChange($this->read($id), $change, [], ['accountLabel' => '21820000', 'acquisitionVat' => TRUE], $accountingMode.', un autre compte');

		}

	}

	/** La structure devient redevable de la TVA à cette date. */
	private function setVatFrom(string $date): void {

		\structure\ConfigurationHistoryLib::createForPeriod($this->eStructure, 'hasVat', FALSE, '2024-01-01');
		\structure\ConfigurationHistoryLib::createForPeriod($this->eStructure, 'hasVat', TRUE, $date);
		\structure\ConfigurationLib::forget($this->eStructure);

	}

	private function deleteVatHistory(): void {

		\structure\ConfigurationHistory::model()
			->whereStructure($this->eStructure)
			->whereField('hasVat')
			->delete();

		\structure\ConfigurationLib::forget($this->eStructure);

	}

	/** Un booléen à la place de la date rendait une erreur 500. */
	public function testEachRegimeABooleanIsNotADate(): void {

		$this->eachRegime(function(string $accountingMode, bool $hasVat) {

			$this->setRegime($accountingMode, $hasVat);

			$label = self::getRegimeLabel($accountingMode, $hasVat);
			$body = $this->getBody($accountingMode);
			$read = $this->create($body, $label);

			foreach([FALSE, TRUE] as $value) {

				$bodyRefused = ['acquisitionDate' => $value] + $body;

				foreach(['création' => $this->post($bodyRefused), 'modification' => $this->put($read['id'], $bodyRefused)] as $name => $response) {

					$this->assertEquals([400, 'Asset::acquisitionDate.check', 'Indiquez une date valide.'], [$response['status'], $response['body'][0]['code'] ?? NULL, $response['body'][0]['message'] ?? NULL], $label.$name.' : '.json_encode($response['body'], JSON_UNESCAPED_UNICODE));

				}

			}

			$this->assertEquals($read, $this->read($read['id']), $label.'la fiche reste telle quelle');

		});

	}

	/** `isExcess` était obligatoire et recalculé : il se lit seulement, et le corps relu qui le porte passe. */
	public function testEachRegimeIsExcessIsReadOnly(): void {

		$this->eachRegime(function(string $accountingMode, bool $hasVat) {

			$this->setRegime($accountingMode, $hasVat);

			$label = self::getRegimeLabel($accountingMode, $hasVat);

			// Une durée fiscale plus courte ouvre le dérogatoire, que le livre des recettes n'a pas
			$body = $this->getBody($accountingMode, ['fiscalDuration' => 36]);
			$isExcess = (self::isCashReceipts($accountingMode) === FALSE);

			$read = $this->create($body, $label.'sans isExcess');

			$this->assertEquals($isExcess, $read['isExcess'], $label.'il est calculé');

			foreach([TRUE, FALSE] as $value) {

				$response = $this->post(['isExcess' => $value] + $body);

				$this->assertEquals([400, 'property_not_written'], [$response['status'], $response['body'][0]['code'] ?? NULL], $label.'à la création');

				$response = $this->put($read['id'], ['isExcess' => $value] + $body);

				if($value === $isExcess) {
					$this->assertEquals(200, $response['status'], $label.'la valeur relue : '.json_encode($response['body'], JSON_UNESCAPED_UNICODE));
				} else {
					$this->assertEquals([400, 'property_not_written'], [$response['status'], $response['body'][0]['code'] ?? NULL], $label.'une autre valeur');
				}

			}

		});

	}

	/** L'écran, la formation et la reprise d'un bilan construisent sans origine : rien n'y est refusé, et les mêmes valeurs sont écrites. */
	public function testEachRegimeOutsideTheApiNothingIsRefused(): void {

		$this->eachRegime(function(string $accountingMode, bool $hasVat) {

			$this->setRegime($accountingMode, $hasVat);

			foreach($this->getReplaced($accountingMode, $hasVat) as [$property, $accountNumber, $value, , $valueNull]) {

				$label = self::getRegimeLabel($accountingMode, $hasVat).$property.' sur '.$accountNumber;

				$input = array_map(
					fn(mixed $value) => is_bool($value) ? (string)(int)$value : (string)$value,
					$this->getBodyOf($accountingMode, $accountNumber, [$property => $value, 'isExcess' => FALSE])
				);

				$fw = new \FailWatch();

				$eAsset = new Asset();
				$eAsset->build(AssetLib::getPropertiesCreate(), $input, new \PropertyList('create'));

				$this->assertTrue($fw->ok(), $label.' : '.json_encode($fw->get()));
				$this->assertEquals($valueNull, $eAsset[$property], $label.', la valeur fixée');

			}

		});

	}

	/**
	 * Le formulaire de modification poste ce qu'il montre : la TVA déduite d'une fiche dont la structure n'est plus
	 * redevable, et, au livre, la durée du champ qu'il cache. L'écran garde sa règle, qui les remplace. Le mode, qu'il
	 * ne poste pas au livre, devient linéaire.
	 */
	public function testEachRegimeTheFormStillReplaces(): void {

		$this->eachRegime(function(string $accountingMode, bool $hasVat) {

			$this->setRegime(\financialYear\FinancialYear::ACCOUNTING, TRUE);

			$label = self::getRegimeLabel($accountingMode, $hasVat);
			$isCashReceipts = self::isCashReceipts($accountingMode);

			$id = $this->create($this->getBody(\financialYear\FinancialYear::ACCOUNTING, ['economicMode' => Asset::DEGRESSIVE, 'fiscalMode' => Asset::DEGRESSIVE, 'acquisitionVat' => TRUE]), $label)['id'];
			$idLand = $this->create($this->getBodyWithout(\financialYear\FinancialYear::ACCOUNTING, self::ACCOUNT_LAND, ['fiscalDuration' => 60]), $label)['id'];

			$this->setRegime($accountingMode, $hasVat);

			$modes = $isCashReceipts ? [] : ['accountLabel' => self::LABEL, 'residualValue' => '0', 'economicMode' => Asset::DEGRESSIVE, 'fiscalMode' => Asset::DEGRESSIVE, 'economicDuration' => '60', 'economicDurationScale' => 'month', 'economicAmortization' => '0'];

			$eAsset = $this->buildForm($id, $modes + [
				'accountNumber' => self::ACCOUNT,
				'description' => 'Modifiée',
				'value' => '1200',
				'acquisitionDate' => self::DATE,
				'acquisitionVat' => '1',
				'startDate' => self::DATE,
				'fiscalDuration' => '60',
				'fiscalDurationScale' => 'month',
			], [], $label);

			$this->assertEquals(
				[TRUE, $isCashReceipts ? Asset::LINEAR : Asset::DEGRESSIVE, $isCashReceipts ? Asset::WITHOUT : Asset::DEGRESSIVE],
				[$eAsset['acquisitionVat'], $eAsset['fiscalMode'], $eAsset['economicMode']],
				$label.'TVA, mode fiscal, mode économique'
			);

			$modes = $isCashReceipts ? [] : ['accountLabel' => '21100000', 'residualValue' => '0', 'economicMode' => Asset::WITHOUT, 'fiscalMode' => Asset::WITHOUT, 'economicAmortization' => '0'];

			$eAsset = $this->buildForm($idLand, $modes + [
				'accountNumber' => self::ACCOUNT_LAND,
				'description' => 'Modifiée',
				'value' => '1200',
				'acquisitionDate' => self::DATE,
				'startDate' => self::DATE,
				'fiscalDuration' => '60',
				'fiscalDurationScale' => 'month',
			], [], $label);

			$this->assertEquals($isCashReceipts ? NULL : 60, $eAsset['fiscalDuration'], $label.'la durée du terrain');

		});

	}

	/**
	 * Le compte se construit avant la date, à l'écran aussi : vider la date d'acquisition d'une fiche la retirait sans un
	 * mot, une date à venir était reprochée à la mise en service, et une immobilisation en cours pouvait garder une date.
	 */
	public function testEachRegimeTheFormJudgesTheAcquisitionDate(): void {

		$this->eachRegime(function(string $accountingMode, bool $hasVat) {

			$this->setRegime($accountingMode, $hasVat);

			$label = self::getRegimeLabel($accountingMode, $hasVat);
			$body = $this->getBody($accountingMode);
			$id = $this->create($body, $label)['id'];

			$form = array_map(fn(mixed $value) => (string)$value, $body) + ['fiscalDurationScale' => 'month', 'economicDurationScale' => 'month'];

			foreach([
				'Asset::acquisitionDate.inProgress' => ['', "Indiquez une date valide."],
				'Asset::acquisitionDate.future' => ['2026-07-01', "Cette date ne peut pas être dans le futur."],
			] as $fail => [$acquisitionDate, $message]) {

				$this->buildForm($id, ['acquisitionDate' => $acquisitionDate, 'startDate' => '2026-07-01'] + $form, [$fail], $label.$fail);
				$this->assertEquals($message, AlertUi::getError($fail), $label.$fail.', sa phrase');

			}

			$response = $this->put($id, ['acquisitionDate' => NULL] + $body);

			$this->assertEquals([400, ['Asset::acquisitionDate.inProgress']], [$response['status'], array_column($response['body'], 'code')], $label.'l\'API aussi');

		});

		// Le formulaire d'une immobilisation en cours ne montre pas la date, et ne la poste pas
		$this->setRegime(\financialYear\FinancialYear::ACCOUNTING, TRUE);

		$id = $this->create($this->getBodyWithout(\financialYear\FinancialYear::ACCOUNTING, self::ACCOUNT_IN_PROGRESS), 'en cours')['id'];

		$eAsset = $this->buildForm($id, ['accountNumber' => self::ACCOUNT_IN_PROGRESS, 'accountLabel' => '23000000', 'description' => 'Modifiée', 'value' => '1200', 'acquisitionVat' => ''], [], 'en cours');

		$this->assertEquals([NULL, Asset::WITHOUT], [$eAsset['acquisitionDate'], $eAsset['economicMode']], 'en cours, sans date ni amortissement');

		// Une fiche qui passe au compte d'une immobilisation en cours perd la date que le formulaire montrait encore
		$body = $this->getBody(\financialYear\FinancialYear::ACCOUNTING);
		$id = $this->create($body, 'qui devient en cours')['id'];

		$eAsset = $this->buildForm($id, ['accountNumber' => self::ACCOUNT_IN_PROGRESS, 'accountLabel' => '23000000'] + array_map(fn(mixed $value) => (string)$value, $body), [], 'qui devient en cours');

		$this->assertEquals(NULL, $eAsset['acquisitionDate'], 'la date ne reste pas');

	}

	/** La fiche construite comme `doUpdate` la construit, et les refus attendus. */
	private function buildForm(int $id, array $input, array $fails, string $label): Asset {

		$eAsset = AssetLib::getById($id);

		$fw = new \FailWatch();

		$eAsset->build(AssetLib::getPropertiesUpdate(), $input, new \PropertyList('update'));

		$this->assertEquals($fails, array_map(fn(array $fail) => $fail[1], $fw->get()), $label.' : '.json_encode($fw->get()));

		return $eAsset;

	}

	/** Chaque champ jugé l'est par sa déclaration : un septième demanderait sa phrase, ses cas et sa dépendance ici. */
	public function testTheDeclaredFields(): void {

		$l = new \PropertyList();
		Asset::properties($l);

		$properties = array_keys(array_filter($l->getDeclared(), fn(\Property $property) => $property->unavailable));
		sort($properties);

		$this->assertEquals(self::PROPERTIES, $properties);

	}

}
?>
