<?php
namespace asset;

/**
 * Contrôle de réconciliation du BRUT des immobilisations (AssetLib::getBrutDiscrepancies) :
 * registre des fiches (Σ value) vs journal 2xx fenêtré, par classe. Depuis que le bilan part des
 * écritures (le brut vient du journal), ce contrôle surface les divergences que le bilan ne montre
 * plus de lui-même : fiche sans écriture (gap > 0) ou écriture sans fiche (gap < 0).
 *
 * Sur F5, exercice 2026 : le tracteur de 12 000 € est écrit en 2154 et repris par l'à-nouveau, sans
 * fiche au registre. Les cas posent dans leur transaction les fiches qui les distinguent, et sortent
 * ou mettent en service par le Lib, qui écrit les écritures que le journal rapproche.
 *
 * Le classement des écarts par geste (`groupBrutDiscrepancies()`) ne lit pas la base : ses écarts sont posés à la main.
 *
 * Lancement : dev/test package=asset file=BrutReconciliation
 */
class BrutReconciliationTest extends AssetFixtureTest {

	const STRUCTURE = \structure\FixtureLib::F5;

	public function testDetectsEntryWithoutAsset(): void {

		$eFinancialYear = $this->getFinancialYear();

		$discrepancies = $this->getDiscrepancies($eFinancialYear);

		$this->assertEquals(
			['register' => 0.0, 'journal' => 12000.0, 'gap' => -12000.0],
			$this->round($discrepancies['215'] ?? []),
			'écart sur la classe 215, écriture sans fiche : registre vide, journal et gap de 12 000'
		);

	}

	public function testDetectsAssetsWithoutEntry(): void {

		$eFinancialYear = $this->getFinancialYear();

		self::asset($eFinancialYear, [
			'accountNumber' => '213',
			'accountLabel' => '21310000',
			'value' => 1200.0,
		]);

		$discrepancies = $this->getDiscrepancies($eFinancialYear);

		$this->assertEquals(
			['register' => 1200.0, 'journal' => 0.0, 'gap' => 1200.0],
			$this->round($discrepancies['213'] ?? []),
			'écart sur la classe 213, fiche sans écriture : registre et gap de 1 200, journal vide'
		);

	}

	public function testSilentOnConcordant(): void {

		$eFinancialYear = $this->getFinancialYear();

		self::asset($eFinancialYear, ['value' => 12000.0]);

		$this->assertEquals([], $this->getDiscrepancies($eFinancialYear), 'registre brut concordant avec le journal, aucun écart');

	}

	/** Une dépréciation au 29x corrige la valeur nette (PCG 1212-29) : ni le registre ni le journal ne la comptent au brut. */
	public function testDepreciationIsNotGross(): void {

		$eFinancialYear = $this->getFinancialYear();

		$eAsset = self::asset($eFinancialYear, ['value' => 12000.0]);

		\user\ConnectionLib::setOnline($this->getUser());

		// Sans build() : le formulaire borne le montant par la valeur à la clôture, que le décor ne pose pas
		DepreciationLib::create(new Depreciation([
			'asset' => $eAsset,
			'financialYear' => $eFinancialYear,
			'amount' => 3000.0,
			'way' => Depreciation::DOTATION,
			'type' => Depreciation::NORMAL,
			'reason' => 'Décor',
		]));

		DepreciationLib::write($eFinancialYear, AssetLib::getById($eAsset['id']), \journal\JournalCodeLib::askByCode(\journal\JournalSetting::JOURNAL_CODE_OD_BILAN), simulate: FALSE);

		$this->assertEquals([3000.0], $this->getDepreciationAmounts($eFinancialYear), 'la dépréciation est au 29');
		$this->assertEquals([], $this->getDiscrepancies($eFinancialYear), 'aucun écart de brut');

	}

	/**
	 * Un 29x saisi sans fiche n'est ni un écart de brut, ni une écriture à rattacher : aucune fiche ne le prend. La clôture
	 * le montre parmi les dépréciations saisies à la main, ici sans parler de doublon puisqu'elle n'en écrit aucune.
	 */
	public function testManualDepreciationStaysInTheClosing(): void {

		$eFinancialYear = $this->getFinancialYear();

		self::asset($eFinancialYear, ['value' => 12000.0]);

		\user\ConnectionLib::setOnline($this->getUser());

		$eOperation = $this->createOperation($eFinancialYear, '29154000');

		$data = \financialYear\ClosingLib::getChecksData($this->eStructure, $eFinancialYear);

		$this->assertEquals([], $data['brutDiscrepancies'], 'pas d\'écart de brut');
		$this->assertEquals([$eOperation['id']], $data['cOperationManualDepreciation']->getIds(), 'lue parmi les dépréciations sans fiche');
		$this->assertFalse(in_array($eOperation['id'], $data['cOperationMissingAsset']->getIds()), 'et non parmi les écritures à rattacher');
		$this->assertFalse($data['hasDepreciationToWrite'], 'la clôture n\'écrit aucune dépréciation');

		$checks = array_column(\financialYear\ClosingLib::getChecks($this->eStructure, $eFinancialYear, $data), NULL, 'key');

		$this->assertEquals(FALSE, $checks['manualDepreciation']['isDuplicate'] ?? NULL, 'le point de la clôture la montre');

	}

	/**
	 * Une dépréciation saisie au premier jour de l'exercice est montrée comme les autres. Celle que l'ouverture reporte, ou
	 * qu'un FEC apporte parmi ses à-nouveaux, ne l'est pas.
	 */
	public function testManualDepreciationOnTheFirstDay(): void {

		$eFinancialYear = $this->getFinancialYear();

		\user\ConnectionLib::setOnline($this->getUser());

		$first = ['date' => $eFinancialYear['startDate']];
		$hash = fn(string $letter) => ['hash' => \journal\OperationLib::generateHash($letter)];

		$eOperation = $this->createOperation($eFinancialYear, '29154000', $first);
		$this->createOperation($eFinancialYear, '29154000', $first + ['isOpening' => TRUE] + $hash(\journal\JournalSetting::HASH_LETTER_RETAINED));
		$this->createOperation($eFinancialYear, '29154000', $first + $hash(\journal\JournalSetting::HASH_LETTER_RETAINED));
		$this->createOperation($eFinancialYear, '29154000', $first + ['isOpening' => TRUE] + $hash(\journal\JournalSetting::HASH_LETTER_FEC_IMPORT));

		$this->assertEquals([$eOperation['id']], \journal\OperationLib::getDepreciationWithoutAsset($eFinancialYear)->getIds(), 'la seule saisie');

	}

	/**
	 * 3 000 € dépréciés sur l'exercice précédent, saisis au premier jour pour ouvrir les comptes : rien ne conseille de
	 * les retirer, que la clôture enregistre une dépréciation ou non.
	 */
	public function testDepreciationResumedOnTheFirstDayIsKept(): void {

		$eFinancialYear = $this->getFinancialYear();
		$eAsset = self::asset($eFinancialYear, ['value' => 12000.0]);

		\user\ConnectionLib::setOnline($this->getUser());

		$this->createOperation($eFinancialYear, '29154000', ['date' => $eFinancialYear['startDate'], 'amount' => 3000.0]);

		foreach([NULL, Depreciation::DOTATION, Depreciation::RECOVERY] as $way) {

			if($way === Depreciation::DOTATION) {

				DepreciationLib::create(new Depreciation([
					'asset' => $eAsset,
					'financialYear' => $eFinancialYear,
					'amount' => 500.0,
					'way' => Depreciation::DOTATION,
					'type' => Depreciation::NORMAL,
					'reason' => 'Décor',
				]));

			} else if($way === Depreciation::RECOVERY) {
				Depreciation::model()->whereAsset($eAsset)->update(['way' => $way]);
			}

			$data = \financialYear\ClosingLib::getChecksData($this->eStructure, $eFinancialYear);
			$check = array_column(\financialYear\ClosingLib::getChecks($this->eStructure, $eFinancialYear, $data), NULL, 'key')['manualDepreciation'];
			$text = mb_strtolower(\financialYear\FinancialYearUi::getCheckTitle($check, $eFinancialYear).\financialYear\FinancialYearUi::getCheckDetail($check, $eFinancialYear));

			$this->assertFalse(str_contains($text, 'supprim'), 'aucun conseil de suppression');
			$this->assertEquals($way === Depreciation::DOTATION, str_contains($text, 'une dépréciation sera aussi enregistrée à la clôture'), 'la clôture annonce une dépréciation, pas une reprise');

		}

	}

	/** Le filtre des écritures d'immobilisation du livre journal ne retient pas une dépréciation, rattachable à aucune fiche. */
	public function testJournalFilterLeavesTheDepreciationsOut(): void {

		$eFinancialYear = $this->getFinancialYear();

		\user\ConnectionLib::setOnline($this->getUser());

		$imported = ['hash' => \journal\OperationLib::generateHash(\journal\JournalSetting::HASH_LETTER_FEC_IMPORT)];

		$eOperationWithoutAsset = $this->createOperation($eFinancialYear, '21540000');
		$eOperationImported = $this->createOperation($eFinancialYear, '21540000', $imported);
		$eOperationDepreciation = $this->createOperation($eFinancialYear, '29154000');

		foreach([1 => [$eOperationWithoutAsset['id']], 0 => [$eOperationImported['id']]] as $needsAsset => $expected) {

			$ids = \journal\OperationLib::applySearch(new \Search(['financialYear' => $eFinancialYear, 'needsAsset' => $needsAsset]))
				->select('id')
				->whereId('IN', [$eOperationWithoutAsset['id'], $eOperationImported['id'], $eOperationDepreciation['id']])
				->getCollection()
				->getIds();

			$this->assertEquals($expected, $ids, 'filtre à '.$needsAsset);

		}

	}

	private function createOperation(\financialYear\FinancialYear $eFinancialYear, string $accountLabel, array $values = []): \journal\Operation {

		$eOperation = new \journal\Operation($values + [
			'accountNumber' => substr($accountLabel, 0, 4),
			'accountLabel' => $accountLabel,
			'date' => $eFinancialYear['endDate'],
			'occurredAt' => $values['date'] ?? $eFinancialYear['endDate'],
			'description' => 'Écriture saisie',
			'amount' => 700.0,
			'type' => \journal\Operation::CREDIT,
			'financialYear' => $eFinancialYear,
			'hash' => \journal\OperationLib::generateHash(\journal\JournalSetting::HASH_LETTER_ASSETS),
			'journalCode' => \journal\JournalCodeLib::askByCode(\journal\JournalSetting::JOURNAL_CODE_OD),
		]);

		\journal\Operation::model()->insert($eOperation);

		return $eOperation;

	}

	private function getDepreciationAmounts(\financialYear\FinancialYear $eFinancialYear): array {

		return \journal\Operation::model()
			->select(['amount'])
			->whereAccountLabel('LIKE', \account\AccountSetting::ASSET_DEPRECIATION_CLASS.'%')
			->whereFinancialYear($eFinancialYear)
			->getCollection()
			->getColumn('amount');

	}

	/** Un bien sorti dans l'exercice a soldé son 2xx : il ne compte plus au brut de la clôture. */
	public function testDisposalInTheYearLeavesTheGross(): void {

		$eFinancialYear = $this->getFinancialYear();

		$eAsset = self::asset($eFinancialYear, ['value' => 12000.0]);

		\user\ConnectionLib::setOnline($this->getUser());

		AssetLib::dispose($eAsset, [
			'disposalReason' => Asset::SCRAPPING,
			'endedDate' => '2026-06-30',
		], simulate: FALSE);

		$this->assertEquals([], $this->getDiscrepancies($eFinancialYear), 'le tracteur mis au rebut a quitté le 2154 et le registre du brut, aucun écart');

	}

	/** Une cession partielle garde au brut la part restante, portée par la fiche scindée. */
	public function testPartialDisposalKeepsTheRemainder(): void {

		$eFinancialYear = $this->getFinancialYear();

		$eAsset = self::asset($eFinancialYear, ['value' => 12000.0]);

		\user\ConnectionLib::setOnline($this->getUser());

		AssetLib::disposeFromInput($eAsset, [
			'disposalReason' => Asset::SCRAPPING,
			'endedDate' => '2026-06-30',
			'disposedValue' => '4000',
		], sale: FALSE);

		$this->assertEquals([], $this->getDiscrepancies($eFinancialYear), 'la part sortie (4 000) a quitté le 2154 et le registre, la part gardée (8 000) reste aux deux');

	}

	/**
	 * Une immobilisation en cours compte au 23x jusqu'à sa mise en service, et la fiche née prend le
	 * relais au 21x. Le décor n'écrit pas l'achat au 2313 : le registre se lit seul, colonne `register`.
	 */
	public function testPutInServiceMovesTheGross(): void {

		$eFinancialYear = $this->getFinancialYear();
		$eFinancialYearNext = $this->findFinancialYearByYear('2027');

		$eAssetInProgress = $this->createInProgress(8000.0);

		$this->assertEquals(8000.0, $this->getRegister($eFinancialYear, '231'), 'en attente, elle compte au 231');

		\user\ConnectionLib::setOnline($this->getUser());

		// La date d'achat de la fiche née ne peut pas être future.
		$this->setClock('2027-03-15 12:00:00');

		self::asset($eFinancialYearNext, [
			'accountNumber' => '2131',
			'accountLabel' => '21310000',
			'value' => 8000.0,
			'acquisitionDate' => '2027-03-01',
			'startDate' => '2027-03-01',
		], $eAssetInProgress);

		$this->assertEquals(8000.0, $this->getRegister($eFinancialYear, '231'), 'mise en service l\'exercice suivant, elle compte encore au 231 à la clôture de 2026');
		$this->assertEquals(0.0, $this->getRegister($eFinancialYearNext, '231'), 'et plus à la clôture de 2027');
		$this->assertFalse(array_key_exists('213', $this->getDiscrepancies($eFinancialYearNext)), 'où la fiche née compte au 213, autant que l\'écriture de mise en service');

	}

	/** Le même rapprochement, lu par la clôture : un bien sorti dans l'exercice n'y lève plus d'écart. */
	public function testClosingReadsTheSameGross(): void {

		$eFinancialYear = $this->getFinancialYear();

		$this->assertEquals(
			['register' => 0.0, 'journal' => 12000.0, 'gap' => -12000.0],
			$this->round(\financialYear\ClosingLib::getChecksData($this->eStructure, $eFinancialYear)['brutDiscrepancies']['215'] ?? []),
			'sans fiche, la clôture relève le tracteur comme avant'
		);

		$eAsset = self::asset($eFinancialYear, ['value' => 12000.0]);

		\user\ConnectionLib::setOnline($this->getUser());

		AssetLib::dispose($eAsset, [
			'disposalReason' => Asset::SCRAPPING,
			'endedDate' => '2026-06-30',
		], simulate: FALSE);

		$this->assertEquals([], \financialYear\ClosingLib::getChecksData($this->eStructure, $eFinancialYear)['brutDiscrepancies'], 'mis au rebut dans l\'exercice, il n\'y lève plus d\'écart');

	}

	/** Le même rapprochement, lu par la vérification d'une reprise de FEC sur l'exercice repris. */
	public function testFecVerifyReadsTheSameGross(): void {

		$eFinancialYear = $this->getFinancialYear();

		// Sans build() : la vérification ne lit de l'import que son exercice et son statut, et le
		// formulaire ne crée un import que depuis un fichier FEC, que ce cas n'a pas besoin de lire.
		$eImport = new \financialYear\Import([
			'financialYear' => $eFinancialYear,
			'filename' => 'FEC 2026',
			'status' => \financialYear\Import::DONE,
			'content' => '',
			'createdBy' => $this->getUser(),
		]);

		\financialYear\Import::model()->insert($eImport);

		$this->assertEquals(
			['ok' => FALSE, 'lines' => ['215 {"register":0,"journal":12000,"gap":-12000}']],
			$this->getFecVerifyCheck(),
			'sans fiche, la vérification relève le tracteur comme avant'
		);

		$eAsset = self::asset($eFinancialYear, ['value' => 12000.0]);

		\user\ConnectionLib::setOnline($this->getUser());

		AssetLib::dispose($eAsset, [
			'disposalReason' => Asset::SCRAPPING,
			'endedDate' => '2026-06-30',
		], simulate: FALSE);

		$this->assertEquals(['ok' => TRUE, 'lines' => []], $this->getFecVerifyCheck(), 'mis au rebut dans l\'exercice, il n\'y lève plus d\'écart');

	}

	/**
	 * Le contrôle « valeurs brutes au bilan » de la vérification, réduit à son verdict et à ses lignes. La
	 * section des immobilisations se lit seule : les autres relisent le fichier FEC, que l'import du cas ne porte pas.
	 */
	private function getFecVerifyCheck(): array {

		$section = ['checks' => []];

		new \ReflectionMethod(\financialYear\FecVerifyLib::class, 'verifyAsset')
			->invokeArgs(NULL, [new \Collection([$this->findFinancialYearByYear('2026')]), &$section]);

		foreach($section['checks'] as $check) {

			if($check['label'] === 'valeurs brutes au bilan') {
				return ['ok' => $check['ok'], 'lines' => $check['lines']];
			}

		}

		return [];

	}

	/** Chaque écart va au geste qui le lève, et un bien sur deux comptes n'en reçoit qu'un, à côté d'autres écarts. */
	public function testGroups(): void {

		$this->assertGroups(
			['withoutOperation' => [213], 'withoutAsset' => [205, 218], 'withoutAssetInProgress' => [231]],
			['218' => -948.65, '231' => -1315.61, '213' => 700.0, '205' => -385.07],
			'chacun selon son sens, et les immobilisations en cours à part'
		);

		$this->assertGroups(
			['otherAccount' => [215, 218], 'withoutAsset' => [201], 'withoutAssetInProgress' => [231]],
			['215' => 833.0, '218' => -833.0, '231' => -1973.75, '201' => -24.9],
			'un bien sur deux comptes, à côté de deux autres écarts'
		);

		$this->assertGroups(
			['otherAccount' => [207, 211, 246]],
			['207' => 33760.0, '211' => 8440.0, '246' => -42200.0],
			'un montant réparti sur plusieurs comptes'
		);

		$this->assertGroups(
			['otherAccount' => [213, 218], 'withoutOperation' => [215], 'withoutAsset' => [205]],
			['213' => 500.0, '215' => 500.0, '218' => -500.0, '205' => -90.0],
			'une écriture ne répond qu\'à une fiche'
		);

		$this->assertGroups(
			['otherAccount' => [213, 218], 'withoutAsset' => [205]],
			['213' => 501.0, '218' => -500.0, '205' => -90.0],
			'à un euro près, le même bien'
		);

		$this->assertGroups(
			['otherAccount' => [213, 218], 'withoutAsset' => [205]],
			['213' => -500.0, '218' => 500.0, '205' => -90.0],
			'la fiche sur le compte le plus haut, les comptes restent dans l\'ordre'
		);

		$this->assertGroups(
			['withoutOperation' => [213], 'withoutAsset' => [205, 218]],
			['213' => 501.01, '218' => -500.0, '205' => -90.0],
			'au-delà, deux écarts'
		);

		$this->assertGroups(
			['withoutAssetInProgress' => [231], 'advance' => [237, 238]],
			['238' => -217.37, '231' => -29491.61, '237' => -50.0],
			'une avance n\'est pas une immobilisation en cours'
		);

		$this->assertGroups(
			['withoutOperation' => [238]],
			['238' => 900.0],
			'une fiche tenue sur un compte d\'avance, sans son écriture'
		);

		$this->assertGroups([], [], 'aucun écart');

	}

	/** @param array $gaps L'écart de chaque classe, fiches moins écritures */
	private function assertGroups(array $expected, array $gaps, string $label): void {

		$discrepancies = array_map(fn(float $gap) => ['register' => max($gap, 0.0), 'journal' => max(-$gap, 0.0), 'gap' => $gap], $gaps);
		$groups = AssetLib::groupBrutDiscrepancies($discrepancies);

		$this->assertEquals(
			$expected + ['otherAccount' => [], 'withoutOperation' => [], 'withoutAsset' => [], 'withoutAssetInProgress' => [], 'advance' => []],
			array_map(array_keys(...), array_replace($expected, $groups)),
			$label
		);

		$this->assertEquals(count($gaps), count(array_merge(...array_values(array_map(array_keys(...), $groups)))), $label.' : chaque écart une fois');

		foreach($groups as $group) {

			foreach($group as $class => $discrepancy) {
				$this->assertEquals($discrepancies[$class], $discrepancy, $label.' : les montants du '.$class);
			}

		}

	}

	/** Un bien reconnu sur deux comptes et le reste des mêmes comptes qui se compense ne font qu'une ligne par compte, avec toutes ses fiches. */
	public function testGroupsOfTheSameAccounts(): void {

		$get = fn(float $gap, array $assets, bool $isUpdatable, bool $isFrozen) => [
			'gap' => $gap,
			'isUpdatable' => $isUpdatable,
			'isFrozen' => $isFrozen,
			'cAsset' => new \Collection(array_map(fn(int $asset) => new Asset(['id' => $asset]), $assets)),
		];

		$groups = AssetLib::groupBrutDiscrepancies(
			['213' => $get(50.0, [3], TRUE, FALSE), '218' => $get(-50.0, [], TRUE, FALSE)],
			['213' => $get(1000.0, [1, 2], FALSE, TRUE), '218' => $get(-1000.0, [], TRUE, FALSE)]
		);

		$this->assertEquals(
			['213' => [1050.0, TRUE, TRUE, [1, 2, 3]], '218' => [-1050.0, TRUE, FALSE, []]],
			array_map(fn(array $discrepancy) => [$discrepancy['gap'], $discrepancy['isUpdatable'], $discrepancy['isFrozen'], $discrepancy['cAsset']->getIds()], $groups['otherAccount']),
			'les deux parts de chaque compte'
		);
		$this->assertEquals([], array_merge(...array_values(array_diff_key($groups, ['otherAccount' => TRUE]))), 'et rien d\'autre à faire sur ces comptes');

	}

	/** Une dotation enregistrée à une clôture fige sa fiche : le compte dit s'il en reste une à corriger, et s'il en porte de figées. */
	public function testUpdatableByAccount(): void {

		$eFinancialYear = $this->getFinancialYear();

		$add = fn(string $class) => self::asset($eFinancialYear, [
			'accountNumber' => $class,
			'accountLabel' => $class.'10000',
			'value' => 1200.0,
		]);

		$add('213');
		$this->createAmortization($add('218'), $eFinancialYear, Amortization::ECONOMIC);
		$this->assertUpdatable($eFinancialYear, ['213' => [TRUE, FALSE], '215' => [TRUE, FALSE], '218' => [FALSE, TRUE]], 'une fiche libre, une écriture sans fiche, une fiche dotée');

		$add('218');
		$this->assertUpdatable($eFinancialYear, ['213' => [TRUE, FALSE], '215' => [TRUE, FALSE], '218' => [TRUE, TRUE]], 'une fiche libre à côté de la figée');

		// La part gardée d'une cession partielle reçoit des transferts qui ne la figent pas (`AssetLib::hasAmortization()`)
		$this->createAmortization($add('205'), $eFinancialYear, Amortization::TRANSFER);
		$this->assertUpdatable($eFinancialYear, ['205' => [TRUE, FALSE], '213' => [TRUE, FALSE], '215' => [TRUE, FALSE], '218' => [TRUE, TRUE]], 'un transfert ne fige pas');

		$this->createInProgress(5000.0);
		$this->assertUpdatable($eFinancialYear, ['205' => [TRUE, FALSE], '213' => [TRUE, FALSE], '215' => [TRUE, FALSE], '218' => [TRUE, TRUE], '231' => [TRUE, FALSE]], 'une immobilisation en cours, hors des fiches de l\'exercice');

	}

	/** Un bien sorti dans l'exercice ne compte plus au brut : sa dotation de sortie ne fige pas le compte, dont l'écart vient d'une autre fiche. */
	public function testDisposalInTheYearDoesNotFreeze(): void {

		$eFinancialYear = $this->getFinancialYear();

		$input = ['accountNumber' => '213', 'accountLabel' => '21310000', 'value' => 1200.0];

		$eAsset = self::asset($eFinancialYear, $input);
		$this->dispose($eAsset, '2026-06-30');
		$this->createAmortization($eAsset, $eFinancialYear, Amortization::ECONOMIC);

		self::asset($eFinancialYear, $input);
		$this->assertUpdatable($eFinancialYear, ['213' => [TRUE, FALSE], '215' => [TRUE, FALSE]], 'la fiche libre est seule en cause');

	}

	/** Les fiches nommées sont celles dont le montant est l'écart : un bien sorti ou acheté hors de l'exercice n'y est pour rien. */
	public function testMissingAssets(): void {

		$eFinancialYear = $this->getFinancialYear();

		$add = fn(float $value) => self::asset($eFinancialYear, ['accountNumber' => '213', 'accountLabel' => '21310000', 'value' => $value]);

		$getMissing = function() use($eFinancialYear): array {

			$cAsset = AssetLib::getAssetsByFinancialYear($eFinancialYear);

			$missing = array_map(
				fn(array $discrepancy) => $discrepancy['cAsset']->getIds(),
				AssetLib::fillUpdatable($eFinancialYear, AssetLib::getBrutDiscrepancies($eFinancialYear, $cAsset), $cAsset)
			);

			ksort($missing);

			return $missing;

		};

		$this->dispose($add(1200.0), '2026-06-30');
		$eAsset = $add(1200.0);
		$this->assertEquals(['213' => [$eAsset['id']], '215' => []], $getMissing(), 'le bien sorti n\'est pas nommé, et une écriture sans fiche n\'en nomme aucune');

		$eAssetInProgress = $this->createInProgress(5000.0);
		$this->putInService($this->createInProgress(5000.0), '2026-06-30');
		$this->assertEquals(['213' => [$eAsset['id']], '215' => [], '231' => [$eAssetInProgress['id']]], $getMissing(), 'l\'immobilisation en cours mise en service non plus');

		$eAssetOther = $add(0.01);
		$eAssetLast = $add(0.12);
		$this->assertEquals([$eAsset['id'], $eAssetOther['id'], $eAssetLast['id']], $getMissing()['213'], 'toutes, quand leur total est l\'écart, centimes compris');

	}

	/** Une fiche dont l'écriture vient d'être enregistrée sort de la liste, et les autres y restent, qu'elle lui soit rattachée ou non. */
	public function testMissingAssetsAfterAnEntry(): void {

		$eFinancialYear = $this->getFinancialYear();

		$add = fn(float $value) => self::asset($eFinancialYear, ['accountNumber' => '213', 'accountLabel' => '21310000', 'value' => $value]);

		$getMissing = function() use($eFinancialYear): array {

			$cAsset = AssetLib::getAssetsByFinancialYear($eFinancialYear);

			return AssetLib::fillUpdatable($eFinancialYear, AssetLib::getBrutDiscrepancies($eFinancialYear, $cAsset), $cAsset)['213']['cAsset']->getIds();

		};

		$eAssetWritten = $add(1200.0);
		$eAssetLinked = $add(70.0);
		$eAssetLinkedOther = $add(80.0);
		$eAsset = $add(300.0);
		$eAssetLast = $add(20.0);
		$this->assertEquals([$eAssetWritten['id'], $eAssetLinked['id'], $eAssetLinkedOther['id'], $eAsset['id'], $eAssetLast['id']], $getMissing(), 'aucune écriture');

		// Un bien d'un autre exercice, du même montant, n'écrit pas celui-ci
		$this->createOperation($this->findFinancialYearByYear('2025'), '21310000', ['type' => \journal\Operation::DEBIT, 'amount' => 300.0]);
		$this->createOperation($eFinancialYear, '21310000', ['type' => \journal\Operation::DEBIT, 'amount' => 1200.0]);
		$this->assertEquals([$eAssetLinked['id'], $eAssetLinkedOther['id'], $eAsset['id'], $eAssetLast['id']], $getMissing(), 'une écriture du montant de la première, sans rattachement');

		$eOperation = $this->createOperation($eFinancialYear, '21310000', ['type' => \journal\Operation::DEBIT, 'amount' => 150.0]);
		$this->link($eOperation, $eAssetLinked);
		$this->link($eOperation, $eAssetLinkedOther);
		$this->assertEquals([$eAsset['id'], $eAssetLast['id']], $getMissing(), 'une écriture rattachée à deux fiches, dont elle n\'a le montant d\'aucune');

	}

	/** Un achat annulé par une écriture inverse n'a pas de fiche à recevoir, et les autres achats du compte restent nommés. */
	public function testReversedPurchase(): void {

		$eFinancialYear = $this->getFinancialYear();

		$add = fn(string $type, float $amount, string $accountLabel = '21310000') => $this->createOperation($eFinancialYear, $accountLabel, ['type' => $type, 'amount' => $amount, 'hash' => \journal\OperationLib::generateHash(\journal\JournalSetting::HASH_LETTER_WRITE)]);

		$getPurchases = fn() => AssetLib::fillPurchases($eFinancialYear, array_intersect_key($this->getDiscrepancies($eFinancialYear), ['213' => TRUE]))['213']['cOperation']->getIds();

		$eOperation = $add(\journal\Operation::DEBIT, 1200.0);
		$eOperationReversed = $add(\journal\Operation::DEBIT, 112.14);
		$eOperationLast = $add(\journal\Operation::DEBIT, 150.0);
		$this->assertEquals([$eOperation['id'], $eOperationReversed['id'], $eOperationLast['id']], $getPurchases(), 'aucun achat annulé');

		$add(\journal\Operation::CREDIT, 112.14);
		$this->assertEquals([$eOperation['id'], $eOperationLast['id']], $getPurchases(), 'l\'achat annulé n\'est plus nommé');

		// La sortie d'un bien de 1 200 € solde sa fiche, et n'annule pas l'autre achat du même montant
		$eAsset = self::asset($eFinancialYear, ['accountNumber' => '213', 'accountLabel' => '21310000', 'value' => 1200.0]);
		$this->link($add(\journal\Operation::DEBIT, 1200.0), $eAsset);
		$this->link($add(\journal\Operation::CREDIT, 1200.0), $eAsset);
		$this->dispose($eAsset, '2026-06-30');
		$this->assertEquals([$eOperation['id'], $eOperationLast['id']], $getPurchases(), 'la sortie d\'un bien n\'annule aucun achat');

		// Un avoir d'un autre sous-compte n'annule pas l'achat du même montant
		$eOperationCredit = $add(\journal\Operation::CREDIT, 150.0, '21350000');
		$this->assertEquals([$eOperation['id'], $eOperationLast['id'], $eOperationCredit['id']], $getPurchases(), 'l\'avoir est nommé après les achats');

		// Rattaché à la fiche d'un bien, il est déjà déduit
		$eAssetCredited = self::asset($eFinancialYear, ['accountNumber' => '213', 'accountLabel' => '21350000', 'value' => 1000.0]);
		$this->link($add(\journal\Operation::DEBIT, 1000.0, '21350000'), $eAssetCredited);
		$this->link($eOperationCredit, $eAssetCredited);
		Asset::model()->update($eAssetCredited, ['value' => 850.0]);
		$this->assertEquals([$eOperation['id'], $eOperationLast['id']], $getPurchases(), 'l\'avoir rattaché n\'est plus nommé');

		// Rattaché pour une partie, il reste à déduire du reste
		$eOperationPartial = $add(\journal\Operation::CREDIT, 80.0, '21350000');
		$this->link($eOperationPartial, $eAssetCredited, amount: 50.0);
		Asset::model()->update($eAssetCredited, ['value' => 800.0]);
		$this->assertEquals([$eOperation['id'], $eOperationLast['id'], $eOperationPartial['id']], $getPurchases(), 'l\'avoir rattaché en partie est nommé');

	}

	/** Une écriture que la clôture a passée au crédit du compte ne se rattache à aucune fiche : elle n'est pas un avoir à déduire. */
	public function testCreditWrittenByTheClosing(): void {

		$eFinancialYear = $this->getFinancialYear();

		$add = fn(string $type, float $amount, string $letter) => $this->createOperation($eFinancialYear, '21310000', ['type' => $type, 'amount' => $amount, 'hash' => \journal\OperationLib::generateHash($letter)]);

		$getPurchases = function() use($eFinancialYear): array {
			$discrepancy = AssetLib::fillPurchases($eFinancialYear, array_intersect_key($this->getDiscrepancies($eFinancialYear), ['213' => TRUE]))['213'];
			return [$discrepancy['cOperation']->getIds(), $discrepancy['hashes']];
		};

		$eOperation = $add(\journal\Operation::DEBIT, 1200.0, \journal\JournalSetting::HASH_LETTER_WRITE);
		$add(\journal\Operation::CREDIT, 100.0, \journal\JournalSetting::HASH_LETTER_RECONCILIATION);
		$this->assertEquals([[], [$eOperation['hash']]], $getPurchases(), 'l\'écart n\'est le montant d\'aucun achat, et seul l\'achat est à ouvrir');

		$eOperationCredit = $add(\journal\Operation::CREDIT, 200.0, \journal\JournalSetting::HASH_LETTER_WRITE);
		$this->assertEquals([[], [$eOperation['hash'], $eOperationCredit['hash']]], $getPurchases(), 'un avoir saisi est à ouvrir aussi');

		$add(\journal\Operation::DEBIT, 300.0, \journal\JournalSetting::HASH_LETTER_WRITE);
		$this->assertEquals([[$eOperation['id']], [$eOperation['hash']]], $getPurchases(), 'un seul achat a le montant de l\'écart : lui seul est à ouvrir');

	}

	/** Le geste « Rattacher à une fiche » n'est donné qu'à un achat dont une fiche du même compte exact peut prendre le montant. */
	public function testAttachablePurchase(): void {

		$eFinancialYear = $this->getFinancialYear();

		$this->createOperation($eFinancialYear, '21310000', ['type' => \journal\Operation::DEBIT, 'amount' => 700.0, 'hash' => \journal\OperationLib::generateHash(\journal\JournalSetting::HASH_LETTER_WRITE)]);

		$getAttachable = fn() => AssetLib::fillPurchases($eFinancialYear, array_intersect_key($this->getDiscrepancies($eFinancialYear), ['213' => TRUE]))['213']['cOperation']->getColumn('isAttachable');

		$this->assertEquals([FALSE], $getAttachable(), 'aucune fiche');

		$eAsset = self::asset($eFinancialYear, ['accountNumber' => '213', 'accountLabel' => '21350000', 'value' => 1000.0]);
		$this->link($this->createOperation($eFinancialYear, '21350000', ['type' => \journal\Operation::DEBIT, 'amount' => 1000.0]), $eAsset);
		$this->assertEquals([FALSE], $getAttachable(), 'une fiche d\'un autre sous-compte');

		$eAsset = self::asset($eFinancialYear, ['accountNumber' => '213', 'accountLabel' => '21310000', 'value' => 1000.0]);
		$this->link($this->createOperation($eFinancialYear, '21310000', ['type' => \journal\Operation::DEBIT, 'amount' => 1000.0]), $eAsset);
		$this->assertEquals([TRUE], $getAttachable(), 'une fiche du même compte, que l\'achat peut compléter');

		$this->createOperation($eFinancialYear, '21320000', ['type' => \journal\Operation::DEBIT, 'amount' => 300.0, 'hash' => \journal\OperationLib::generateHash(\journal\JournalSetting::HASH_LETTER_WRITE)]);
		$this->assertEquals([TRUE, FALSE], $getAttachable(), 'un second achat, sur un compte sans fiche');

		$this->dispose($eAsset, '2027-02-15');
		$this->assertEquals([FALSE, FALSE], $getAttachable(), 'une fiche qui n\'accepte plus rien');

	}

	/**
	 * Un bien dont la fiche et l'écriture sont sur deux comptes est reconnu à côté d'autres écarts des mêmes comptes, et n'est
	 * plus demandé ni d'un côté ni de l'autre. Le décor porte un écart de plus, le tracteur de 12 000 € du 215.
	 */
	public function testOtherAccount(): void {

		$eFinancialYear = $this->getFinancialYear();

		$add = fn(string $accountLabel, float $amount, array $values = []) => $this->createOperation($eFinancialYear, $accountLabel, $values + ['type' => \journal\Operation::DEBIT, 'amount' => $amount, 'date' => '2026-03-10', 'hash' => \journal\OperationLib::generateHash(\journal\JournalSetting::HASH_LETTER_WRITE)]);
		$addAsset = fn(string $accountLabel, float $value, array $values = []) => self::asset($eFinancialYear, $values + ['accountNumber' => substr($accountLabel, 0, 3), 'accountLabel' => $accountLabel, 'value' => $value, 'acquisitionDate' => '2026-03-10', 'startDate' => '2026-03-10']);

		// La fiche rattachée à une écriture de l'autre compte pour une part, qu'une seconde écriture complète
		$eAsset = $addAsset('21310000', 1000.0);
		$eOperation = $add('21810000', 900.0);
		$this->link($eOperation, $eAsset);
		$add('21810000', 100.0);
		$assetsUnwritten = [$addAsset('21310000', 270.0)['id'], $addAsset('21310000', 30.0)['id']];

		$discrepancies = $this->assertOther(
			['213' => [1000.0, [$eAsset['id']], []], '218' => [-1000.0, [], [$eOperation['id']]]],
			['213' => 300.0, '215' => -12000.0],
			'rattachée, à côté de deux fiches sans écriture'
		);
		$this->assertEquals($assetsUnwritten, $discrepancies['213']['cAsset']->getIds(), 'les deux fiches sans écriture sont encore demandées');

		// La part de la fiche déjà écrite sur son compte n'est pas sur l'autre
		$eOperationOwn = $add('21310000', 400.0);
		$this->link($eOperationOwn, $eAsset, amount: 400.0);
		\journal\OperationAsset::model()->whereOperation($eOperation)->update(['amount' => 600.0]);

		$this->assertOther(
			['213' => [600.0, [$eAsset['id']], []], '218' => [-600.0, [], [$eOperation['id']]]],
			['213' => 300.0, '215' => -12000.0, '218' => -400.0],
			'rattachée à ses deux comptes'
		);

		// Sans rattachement, le même montant le même jour
		$eAssetSame = $addAsset('21410000', 131.58);
		$add('23130000', 50.0);
		$add('23130000', 131.58, ['date' => '2026-03-11']);
		$this->assertOther(
			['213' => [600.0, [$eAsset['id']], []], '218' => [-600.0, [], [$eOperation['id']]]],
			['213' => 300.0, '214' => 131.58, '215' => -12000.0, '218' => -400.0, '231' => -181.58],
			'le même montant, un autre jour'
		);

		$eOperationSame = $add('23130000', 131.58);
		$other = [
			'213' => [600.0, [$eAsset['id']], []], '214' => [131.58, [$eAssetSame['id']], []],
			'218' => [-600.0, [], [$eOperation['id']]], '231' => [-131.58, [], [$eOperationSame['id']]],
		];
		$left = ['213' => 300.0, '215' => -12000.0, '218' => -400.0, '231' => -181.58];
		$this->assertOther($other, $left, 'le même montant le même jour');

		// Une fiche dont l'écriture est sur son compte n'est pas celle d'un achat du même montant sur un autre
		$eAssetWritten = $addAsset('21310000', 77.0);
		$add('21310000', 77.0);
		$add('23130000', 77.0);
		$this->assertOther($other, ['231' => -258.58] + $left, 'une fiche déjà écrite sur son compte');
		$this->assertDiffer(NULL, $eAssetWritten['id'], 'la fiche existe');

		// Deux fiches pour un achat : rien ne dit de laquelle il est
		$eAssetFirst = $addAsset('21410000', 90.0);
		$eAssetSecond = $addAsset('21410000', 90.0);
		$eOperationFirst = $add('23130000', 90.0);
		$this->assertOther($other, ['214' => 180.0, '231' => -348.58] + $left, 'deux fiches pour un seul achat');

		$eOperationSecond = $add('23130000', 90.0);
		$this->assertOther(
			['214' => [311.58, [$eAssetSame['id'], $eAssetFirst['id'], $eAssetSecond['id']], []], '231' => [-311.58, [], [$eOperationSame['id'], $eOperationFirst['id'], $eOperationSecond['id']]]] + $other,
			['231' => -258.58] + $left,
			'deux fiches et deux achats identiques'
		);

	}

	/** La clôture range le même bien comme le bilan : ni fiche à créer, ni écriture à passer pour lui, à côté de ce qui reste à faire. */
	public function testClosingReadsTheOtherAccount(): void {

		$eFinancialYear = $this->getFinancialYear();

		\user\ConnectionLib::setOnline($this->getUser());

		$addAsset = fn(float $value) => self::asset($eFinancialYear, ['accountNumber' => '213', 'accountLabel' => '21310000', 'value' => $value, 'acquisitionDate' => '2026-03-10', 'startDate' => '2026-03-10']);

		$addAsset(250.0);
		$addAsset(80.0);
		$this->createOperation($eFinancialYear, '23130000', ['type' => \journal\Operation::DEBIT, 'amount' => 250.0, 'date' => '2026-03-10', 'hash' => \journal\OperationLib::generateHash(\journal\JournalSetting::HASH_LETTER_WRITE)]);

		$data = \financialYear\ClosingLib::getChecksData($this->eStructure, $eFinancialYear);
		$check = array_column(\financialYear\ClosingLib::getChecks($this->eStructure, $eFinancialYear, $data), NULL, 'key')['assetBrut'];

		$groups = array_map(fn(array $discrepancy) => $discrepancy['groups'], $check['brutDiscrepancies']);
		ksort($groups);

		$this->assertEquals(
			['213' => ['withoutOperation' => 80.0, 'otherAccount' => 250.0], '215' => ['withoutAsset' => -12000.0], '231' => ['otherAccount' => -250.0]],
			$groups,
			'le bien de 250 € est sur deux comptes, la fiche de 80 € attend son écriture'
		);

	}

	/** Un achat annulé par une écriture inverse n'est celui d'aucune fiche, et une fiche figée garde ses autres gestes. */
	public function testOtherAccountStates(): void {

		$eFinancialYear = $this->getFinancialYear();

		$add = fn(string $type, float $amount) => $this->createOperation($eFinancialYear, '23130000', ['type' => $type, 'amount' => $amount, 'date' => '2026-03-10', 'hash' => \journal\OperationLib::generateHash(\journal\JournalSetting::HASH_LETTER_WRITE)]);

		$eAsset = self::asset($eFinancialYear, ['accountNumber' => '213', 'accountLabel' => '21310000', 'value' => 250.0, 'acquisitionDate' => '2026-03-10', 'startDate' => '2026-03-10']);

		$add(\journal\Operation::DEBIT, 1000.0);
		$eOperation = $add(\journal\Operation::DEBIT, 250.0);

		$getStates = fn() => array_map(
			fn(array $discrepancy) => [$discrepancy['isUpdatable'], $discrepancy['isFrozen']],
			AssetLib::getOtherAccount($eFinancialYear, $this->getDiscrepancies($eFinancialYear), AssetLib::getAssetsByFinancialYear($eFinancialYear))
		);

		$this->assertOther(['213' => [250.0, [$eAsset['id']], []], '231' => [-250.0, [], [$eOperation['id']]]], ['215' => -12000.0, '231' => -1000.0], 'un achat du même montant');
		$this->assertEquals(['213' => [TRUE, FALSE], '231' => [TRUE, FALSE]], $getStates(), 'une fiche libre');

		$this->createAmortization($eAsset, $eFinancialYear, Amortization::ECONOMIC);
		$this->assertEquals(['213' => [FALSE, TRUE], '231' => [TRUE, FALSE]], $getStates(), 'une fiche dotée');

		$add(\journal\Operation::CREDIT, 250.0);
		$this->assertOther([], ['213' => 250.0, '215' => -12000.0, '231' => -1000.0], 'l\'achat annulé');

	}

	/**
	 * @param array $other Par compte, la part de l'écart reconnue, ses fiches et ses écritures
	 * @param array $left Par compte, ce qui reste de l'écart
	 * @return array Les écarts restants, avec leurs fiches et leurs achats
	 */
	private function assertOther(array $other, array $left, string $label): array {

		$eFinancialYear = $this->findFinancialYearByYear('2026');
		$cAsset = AssetLib::getAssetsByFinancialYear($eFinancialYear);

		$discrepancies = AssetLib::getBrutDiscrepancies($eFinancialYear, $cAsset);
		$discrepanciesOther = AssetLib::getOtherAccount($eFinancialYear, $discrepancies, $cAsset);
		$discrepanciesLeft = AssetLib::excludeOtherAccount($discrepancies, $discrepanciesOther);

		$otherReceived = array_map(fn(array $discrepancy) => [$discrepancy['gap'], $discrepancy['cAsset']->getIds(), $discrepancy['cOperation']->getIds()], $discrepanciesOther);
		$leftReceived = array_map(fn(array $discrepancy) => $discrepancy['gap'], $discrepanciesLeft);

		foreach([&$other, &$otherReceived, &$left, &$leftReceived] as &$values) {
			ksort($values);
		}

		$this->assertEquals($other, $otherReceived, $label.' : les biens reconnus sur deux comptes');
		$this->assertEquals($left, $leftReceived, $label.' : ce qui reste de chaque écart');

		// Aucun bien reconnu n'est encore demandé, ni comme une fiche absente, ni comme un achat à créer
		$discrepanciesFilled = AssetLib::fillPurchases($eFinancialYear, AssetLib::fillUpdatable($eFinancialYear, $discrepanciesLeft, $cAsset, $discrepanciesOther), $discrepanciesOther);

		foreach($discrepanciesFilled as $discrepancy) {
			$this->assertEquals([], array_intersect($discrepancy['cAsset']->getIds(), array_merge(...array_values(array_column($other, 1)))), $label.' : aucune fiche demandée deux fois');
			$this->assertEquals([], array_intersect($discrepancy['cOperation']->getIds(), array_merge(...array_values(array_column($other, 2)))), $label.' : aucun achat demandé deux fois');
		}

		return $discrepanciesFilled;

	}

	/** Sans à-nouveaux, le bilan n'a que les achats de l'exercice : ceux d'avant ne peuvent pas faire son écart. */
	public function testPurchasesWithoutOpeningBalance(): void {

		$eFinancialYear = clone $this->getFinancialYear();

		$add = fn(\financialYear\FinancialYear $eFinancialYear, float $amount) => $this->createOperation($eFinancialYear, '21310000', ['type' => \journal\Operation::DEBIT, 'amount' => $amount, 'hash' => \journal\OperationLib::generateHash(\journal\JournalSetting::HASH_LETTER_WRITE)])['id'];

		$getPurchases = fn() => AssetLib::fillPurchases($eFinancialYear, array_intersect_key($this->getDiscrepancies($eFinancialYear), ['213' => TRUE]))['213']['cOperation']->getIds();

		$add($this->findFinancialYearByYear('2025'), 1200.0);
		$expected = [$add($eFinancialYear, 500.0), $add($eFinancialYear, 300.0)];

		$eFinancialYear['hasOpeningBalance'] = FALSE;
		$this->assertEquals($expected, $getPurchases(), 'les achats de l\'exercice sont nommés');

		$eFinancialYear['hasOpeningBalance'] = TRUE;
		$this->assertEquals([], $getPurchases(), 'avec des à-nouveaux, l\'achat d\'avant devrait y être aussi : rien ne dit lequel est en cause');

	}

	/** L'écart d'un exercice clos que l'exercice ouvert n'a plus est réglé : corriger la fiche la fausserait. */
	public function testSettledInTheOpenYear(): void {

		$eFinancialYear = $this->getFinancialYear();
		$eFinancialYearClosed = $this->findFinancialYearByYear('2025');

		$getClasses = function(\financialYear\FinancialYear $eFinancialYearOpen) use($eFinancialYearClosed): array {
			$classes = array_map(strval(...), array_keys(AssetLib::excludeSettled($this->getDiscrepancies($eFinancialYearClosed), $eFinancialYearOpen)));
			sort($classes);
			return $classes;
		};

		self::asset($eFinancialYearClosed, ['accountNumber' => '213', 'accountLabel' => '21310000', 'value' => 1200.0], enteredBeforeResumeRule: TRUE);
		$this->assertEquals(['213', '215'], $getClasses($eFinancialYear), 'deux écarts que l\'exercice ouvert a aussi');

		$this->createOperation($eFinancialYear, '21310000', ['type' => \journal\Operation::DEBIT, 'amount' => 1200.0]);
		$this->assertEquals(['215'], $getClasses($eFinancialYear), 'l\'écriture qui manquait est dans l\'exercice ouvert');

		$this->createOperation($eFinancialYear, '21310000', ['type' => \journal\Operation::DEBIT, 'amount' => 500.0]);
		$this->assertEquals(['215'], $getClasses($eFinancialYear), 'un écart de l\'autre sens dans l\'exercice ouvert vient d\'un autre bien');

		$this->assertEquals(['213', '215'], $getClasses(new \financialYear\FinancialYear()), 'sans exercice ouvert');

		$eFinancialYearWithoutOpening = clone $eFinancialYear;
		$eFinancialYearWithoutOpening['hasOpeningBalance'] = FALSE;
		$this->assertEquals(['213', '215'], $getClasses($eFinancialYearWithoutOpening), 'un exercice ouvert sans à-nouveaux ne dit rien des biens d\'avant');

	}

	/** Sans build() : le formulaire refuse un lien au-delà de ce que l'écriture ou la fiche accepte, ce que ces cas ne lisent pas. */
	private function link(\journal\Operation $eOperation, Asset $eAsset, ?float $amount = NULL): void {

		$eOperationAsset = new \journal\OperationAsset([
			'operation' => $eOperation,
			'asset' => $eAsset,
			'amount' => $amount ?? min($eOperation['amount'], $eAsset['value']),
			'mode' => \journal\OperationAsset::MATCH,
		]);

		\journal\OperationAsset::model()->insert($eOperationAsset);

	}

	/** Un bien sorti après l'exercice y compte encore, et sa fiche ne change plus : `Asset::acceptUpdate()`. */
	public function testLaterDisposalFreezes(): void {

		$eFinancialYear = $this->getFinancialYear();

		$input = ['accountNumber' => '213', 'accountLabel' => '21310000', 'value' => 1200.0];

		$this->dispose(self::asset($eFinancialYear, $input), '2027-02-15');
		$this->assertUpdatable($eFinancialYear, ['213' => [FALSE, TRUE], '215' => [TRUE, FALSE]], 'sans aucune dotation');

		self::asset($eFinancialYear, $input);
		$this->assertUpdatable($eFinancialYear, ['213' => [TRUE, TRUE], '215' => [TRUE, FALSE]], 'à côté d\'une fiche libre');

	}

	/** Une dépréciation arrêtée fige sa fiche comme une dotation, une dépréciation à venir non : `Asset::acceptUpdateAll()`. */
	public function testDepreciationFreezesOnceClosed(): void {

		$eFinancialYear = $this->getFinancialYear();

		$eAsset = self::asset($eFinancialYear, ['accountNumber' => '213', 'accountLabel' => '21310000', 'value' => 1200.0]);

		\user\ConnectionLib::setOnline($this->getUser());

		// Sans build() : le formulaire borne le montant par la valeur à la clôture, que le décor ne pose pas
		DepreciationLib::create(new Depreciation([
			'asset' => $eAsset,
			'financialYear' => $eFinancialYear,
			'amount' => 300.0,
			'way' => Depreciation::DOTATION,
			'type' => Depreciation::NORMAL,
			'reason' => 'Décor',
		]));

		$this->assertUpdatable($eFinancialYear, ['213' => [TRUE, FALSE], '215' => [TRUE, FALSE]], 'pas encore enregistrée');

		DepreciationLib::write($eFinancialYear, AssetLib::getById($eAsset['id']), \journal\JournalCodeLib::askByCode(\journal\JournalSetting::JOURNAL_CODE_OD_BILAN), simulate: FALSE);

		$this->assertUpdatable($eFinancialYear, ['213' => [FALSE, TRUE], '215' => [TRUE, FALSE]], 'enregistrée au 29');

		// La page refuse de supprimer un mouvement enregistré : le cas ne garde que l'écriture, comme celle rattachée à la main
		DepreciationLib::delete(Depreciation::model()
			->select(Depreciation::getSelection())
			->whereAsset($eAsset)
			->get());

		$this->assertUpdatable($eFinancialYear, ['213' => [FALSE, TRUE], '215' => [TRUE, FALSE]], 'l\'écriture au 29 seule');

	}

	/** Mise en service, une immobilisation en cours ne change plus. Elle ne compte au 231 que jusque-là, et n'y cache pas celle qui attend encore. */
	public function testPutInServiceFreezes(): void {

		$eFinancialYear = $this->getFinancialYear();

		$eAssetInProgress = $this->createInProgress(8000.0);
		$this->putInService($eAssetInProgress, '2027-03-01');
		$this->assertUpdatable($eFinancialYear, ['215' => [TRUE, FALSE], '231' => [FALSE, TRUE]], 'en service l\'exercice suivant');

		$this->createInProgress(5000.0);
		$this->assertUpdatable($eFinancialYear, ['215' => [TRUE, FALSE], '231' => [TRUE, TRUE]], 'à côté d\'une qui attend encore');

		$this->putInService($eAssetInProgress, '2026-06-30');
		$this->assertUpdatable($eFinancialYear, ['215' => [TRUE, FALSE], '231' => [TRUE, FALSE]], 'en service dans l\'exercice, seule celle qui attend compte');

	}

	/** Sans AssetLib::dispose() : seules la sortie et sa date comptent, sans l'écriture ni la dotation qu'elle passe au journal. */
	private function dispose(Asset $eAsset, string $date): void {

		$eAsset['status'] = Asset::SCRAPPED;
		$eAsset['endedDate'] = $date;

		Asset::model()
			->select(['status', 'endedDate'])
			->update($eAsset);

	}

	/** Sans AssetLib::createFrom() : seule la fin de l'immobilisation en cours compte, sans la fiche née ni son écriture. */
	private function putInService(Asset $eAsset, string $date): void {

		$eAsset['status'] = Asset::ENDED;
		$eAsset['endedDate'] = $date;

		Asset::model()
			->select(['status', 'endedDate'])
			->update($eAsset);

	}

	/** `$expected` : par compte, une fiche est à corriger, une fiche est figée. */
	private function assertUpdatable(\financialYear\FinancialYear $eFinancialYear, array $expected, string $label): void {

		$cAsset = AssetLib::getAssetsByFinancialYear($eFinancialYear);

		$updatable = array_map(
			fn(array $discrepancy) => [$discrepancy['isUpdatable'], $discrepancy['isFrozen']],
			AssetLib::fillUpdatable($eFinancialYear, AssetLib::getBrutDiscrepancies($eFinancialYear, $cAsset), $cAsset)
		);

		ksort($updatable);

		$this->assertEquals($expected, $updatable, $label);

	}

	/** Sans AmortizationLib::amortize() : la dotation est posée seule, sans l'écriture qui la porte au journal et que le cas ne lit pas. */
	private function createAmortization(Asset $eAsset, \financialYear\FinancialYear $eFinancialYear, string $type): void {

		$eAmortization = new Amortization([
			'asset' => $eAsset,
			'amount' => 240.0,
			'type' => $type,
			'date' => $eFinancialYear['endDate'],
			'financialYear' => $eFinancialYear,
		]);

		Amortization::model()->insert($eAmortization);

	}

	/** Le rapprochement sur les fiches de l'exercice, lues une fois comme la liasse les lit. */
	private function getDiscrepancies(\financialYear\FinancialYear $eFinancialYear): array {

		return AssetLib::getBrutDiscrepancies($eFinancialYear, AssetLib::getAssetsByFinancialYear($eFinancialYear));

	}

	/** La valeur que le registre porte sur une classe, que le contrôle ne rend qu'en écart. */
	private function getRegister(\financialYear\FinancialYear $eFinancialYear, string $class): float {

		$discrepancies = $this->getDiscrepancies($eFinancialYear);

		return array_key_exists($class, $discrepancies) ? round($discrepancies[$class]['register'], 2) : 0.0;

	}

	/**
	 * Une immobilisation en cours qui attend sa mise en service. Elle s'écrit sans build() : la fiche n'a ni pièce
	 * d'achat ni amortissement à valider, seul son statut WAITING compte, et le formulaire ne crée une immobilisation en
	 * cours que depuis l'écriture qui la paie, que ce cas n'a pas besoin de poser.
	 */
	private function createInProgress(float $value): Asset {

		$eAsset = new Asset([
			'accountNumber' => '2313',
			'accountLabel' => '23130000',
			'value' => $value,
			'residualValue' => 0.0,
			'description' => 'Hangar en construction',
			'economicMode' => Asset::WITHOUT,
			'economicDuration' => NULL,
			'fiscalMode' => Asset::WITHOUT,
			'fiscalDuration' => NULL,
			'isExcess' => FALSE,
			'isGrant' => FALSE,
			'acquisitionVat' => FALSE,
			'status' => Asset::WAITING,
			'createdBy' => $this->getUser(),
		]);

		Asset::model()->insert($eAsset);

		return $eAsset;

	}

	/** Le triplet d'une classe, arrondi au centime ; vide si le contrôle ne la relève pas. */
	private function round(array $discrepancy): array {

		return array_map(
			fn(float $value) => round($value, 2),
			array_intersect_key($discrepancy, ['register' => TRUE, 'journal' => TRUE, 'gap' => TRUE])
		);

	}

	/**
	 * L'exercice 2026, sans aucune fiche au registre : le contrôle compare les fiches que le cas pose
	 * aux seules écritures du décor.
	 */
	private function getFinancialYear(): \financialYear\FinancialYear {

		$eFinancialYear = $this->findFinancialYearByYear('2026');

		$this->assertEquals(0, Asset::model()->count(), 'aucune fiche d\'immobilisation sur la structure '.static::STRUCTURE.' avant le cas');

		return $eFinancialYear;

	}

}
?>
