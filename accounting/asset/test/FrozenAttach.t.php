<?php
namespace asset;

require_once(LIME_DIRECTORY.'/base/structure/test/PageReplayFixture.php');

/**
 * Une dépense rattachée en complément change la valeur de la fiche. Sur un bien ou une subvention dont le cumul repris
 * solde le plan, aucune clôture ne la doterait : le rattachement est refusé, au débit comme au crédit, que la fiche soit
 * figée ou non. Un terrain suit ses écritures.
 *
 * Une dépense déjà rattachée ne se dissocie plus quand un bilan clos arrêté à sa date ou après fige la fiche, son exercice
 * rouvert ou non. Celle que seuls suivent des exercices ouverts, rouverts ou clos par l'import d'un FEC se dissocie, et un avoir dissocié ne libère pas une fiche figée.
 *
 * Structure F1 du décor, 2025 ouvert le temps de la saisie, dans les quatre régimes.
 *
 * Lancement : dev/test package=asset file=FrozenAttach
 */
class FrozenAttachTest extends \account\AccountingApiTest {

	use \structure\PageReplayFixture;

	const LAND = ['accountNumber' => '211', 'accountLabel' => '21100000', 'economicMode' => Asset::WITHOUT, 'economicDuration' => NULL, 'fiscalMode' => Asset::WITHOUT, 'fiscalDuration' => NULL];
	const RESUMED = ['acquisitionDate' => '2015-01-01', 'startDate' => '2015-01-01', 'resumeDate' => '2025-01-01'];
	const GRANT = ['accountNumber' => '131', 'accountLabel' => '13100000'];

	const REFUSED = [
		'bien amorti' => 'OperationAsset::asset.canAttach',
		'bien amorti à sa résiduelle' => 'OperationAsset::asset.canAttach',
		'bien au cumul trop haut' => 'OperationAsset::asset.canAttach',
		'subvention reprise en entier' => 'OperationAsset::asset.canAttachGrant',
	];

	public function setUp(): void {

		parent::setUp();

		$this->setClock('2026-06-15 12:00:00');

		\user\ConnectionLib::setOnline(AssetFixtureTest::getUserByStructure($this->eStructure)); // Le bouton lit les droits

	}

	/** 2024 clos avant la saisie des fiches, 2025 et 2026 ouverts. */
	private function setTenue(string $accountingMode, bool $hasVat): string {

		$this->setRegime($accountingMode, $hasVat);

		$eFinancialYear2024 = $this->findFinancialYearByYear('2024');

		// Sans build() : seuls comptent le statut, le jour et l'archive que la clôture laisse. Sans 2027, qui empêche d'en rouvrir un
		\financialYear\FinancialYear::model()->whereStartDate('2027-01-01')->delete();
		\financialYear\FinancialYear::model()->update($eFinancialYear2024, ['closeDate' => '2025-03-01']);
		\financialYear\Archive::model()->whereFinancialYear($eFinancialYear2024)->update(['createdAt' => '2025-03-01 11:30:00']);

		foreach(['2025', '2026'] as $year) {

			$eFinancialYear = $this->findFinancialYearByYear($year);

			\financialYear\Archive::model()->whereFinancialYear($eFinancialYear)->delete();
			\financialYear\Import::model()->whereFinancialYear($eFinancialYear)->delete();
			\financialYear\FinancialYear::model()->update($eFinancialYear, ['status' => \financialYear\FinancialYear::OPEN, 'closeDate' => NULL]);

		}

		\financialYear\FinancialYearLib::deleteCache($this->eStructure);

		\structure\StructureLib::loadAccountingApi(\structure\Structure::getConnected());

		$this->assertDecorPresent($this->findFinancialYearByYear('2026')->isClosed() === FALSE, 'l\'exercice 2026 est ouvert');

		return self::getRegimeLabel($accountingMode, $hasVat);

	}

	/** Sans la clôture du produit, qui doterait les autres fiches du décor : le statut, le jour et l'archive qu'elle laisse. */
	private function close(string $year = '2025'): void {

		$eFinancialYear = $this->findFinancialYearByYear($year);

		\financialYear\FinancialYear::model()->update($eFinancialYear, ['status' => \financialYear\FinancialYear::CLOSE, 'closeDate' => '2026-03-01']);

		$eArchive = new \financialYear\Archive([
			'reason' => \financialYear\Archive::CLOSING,
			'financialYear' => $eFinancialYear,
			'from' => $eFinancialYear['startDate'],
			'to' => $eFinancialYear['endDate'],
			'createdAt' => '2026-03-01 11:30:00',
			'createdBy' => AssetFixtureTest::getUserByStructure($this->eStructure),
		]);

		\financialYear\Archive::model()->insert($eArchive);
		\financialYear\FinancialYearLib::deleteCache($this->eStructure);

	}

	/** L'exercice clos par un fichier déposé clos, sans archive : la ligne que la file écrit, sans build(). */
	private function closeByImport(): void {

		$eFinancialYear = $this->findFinancialYearByYear('2025');

		\financialYear\Archive::model()->whereFinancialYear($eFinancialYear)->delete();

		$eImport = new \financialYear\Import([
			'financialYear' => $eFinancialYear,
			'filename' => 'cloture.txt',
			'status' => \financialYear\Import::DONE,
			'financialYearStatus' => \financialYear\Import::CLOSED,
			'content' => '',
			'rules' => [],
			'createdBy' => AssetFixtureTest::getUserByStructure($this->eStructure),
		]);

		\financialYear\Import::model()->insert($eImport);

		\financialYear\FinancialYear::model()->update($eFinancialYear, ['status' => \financialYear\FinancialYear::CLOSE, 'closeDate' => '2026-03-01']);
		\financialYear\FinancialYearLib::deleteCache($this->eStructure);

	}

	private function createAsset(string $description, array $values): Asset {

		$eAsset = AssetFixtureTest::asset($this->findFinancialYearByYear('2025'), $values + ['value' => 12000.0, 'description' => $description]);

		Asset::model()->whereId($eAsset['id'])->update(['createdAt' => '2026-02-10 09:00:00']); // Le jour de la saisie, que le schéma pose seul

		return $eAsset;

	}

	private function createOperation(string $year, string $accountLabel, string $type, float $amount, ?string $date = NULL): \journal\Operation {

		$eFinancialYear = $this->findFinancialYearByYear($year);

		return \journal\OperationLib::createFromValues([
			'financialYear' => $eFinancialYear['id'],
			'date' => $date ?? $eFinancialYear['startDate'],
			'accountNumber' => mb_substr($accountLabel, 0, 3),
			'accountLabel' => $accountLabel,
			'journalCode' => \journal\JournalCodeLib::askByCode(\journal\JournalSetting::JOURNAL_CODE_OD)['id'],
			'hash' => \journal\OperationLib::generateHash(\journal\JournalSetting::HASH_LETTER_WRITE),
			'description' => 'Complément',
			'type' => $type,
			'amount' => $amount,
		]);

	}

	private function replay(string $name, array $input, array $address = [], ?\stdClass $data = NULL): \Throwable {

		return $this->replayPage(
			'asset/index', $name, 'POST', AssetFixtureTest::getUserByStructure($this->eStructure),
			$input + ['structure' => $this->eStructure['id']],
			address: $address + ['financialYear' => \financialYear\FinancialYearLib::getByDate('2026-06-15')['id']],
			data: $data
		);

	}

	/** Les refus que l'envoi du panneau « Rattacher » rend, une liste vide quand il aboutit. */
	private function attach(\journal\Operation $eOperation, Asset $eAsset, float $amount, string $label, string $mode = \journal\OperationAsset::ADD): array {

		$thrown = $this->replay('doAttach', ['id' => $eOperation['id'], 'mode' => $mode, 'asset' => $eAsset['id'], 'amount' => $amount]);

		if($thrown instanceof \FailAction) {
			return array_column($thrown->getFailWatch()->get(), 1);
		}

		$this->assertEquals(\ReloadAction::class, $thrown::class, $label.', l\'envoi aboutit : '.$this->describeThrown($thrown));

		return [];

	}

	/** Le lien et la valeur d'une dépense rattachée pendant que l'exercice précédent était ouvert, ce que le panneau refuse désormais (`AttachPreviousOpen`). */
	private function attachBefore(\journal\Operation $eOperation, Asset $eAsset): void {

		AssetLib::attach(new \journal\OperationAsset([
			'operation' => \journal\OperationLib::getById($eOperation['id']),
			'asset' => $eAsset,
			'amount' => $eOperation['amount'],
			'mode' => \journal\OperationAsset::ADD,
		]));

	}

	/** Les fiches que le panneau propose à une dépense complémentaire, parmi celles du cas à ce compte. */
	private function search(string $accountLabel, array $assets): array {

		$data = new \stdClass();
		$this->replay('query', ['mode' => \journal\OperationAsset::ADD, 'query' => ''], ['accountLabel' => $accountLabel, 'action' => 'attach'], $data);

		$ids = $data->cAsset->getIds();

		return array_keys(array_filter($assets, fn(Asset $eAsset) => $eAsset['accountLabel'] === $accountLabel and in_array($eAsset['id'], $ids)));

	}

	/**
	 * Un euro au débit puis au crédit, 2025 ouvert puis clos : refusé, il ne change ni la valeur ni ce qui fige la fiche.
	 * Accepté, la valeur le suit.
	 */
	public function testEachRegimeAnAmortizedAssetTakesNoComplement(): void {

		$this->eachRegime(function(string $accountingMode, bool $hasVat) {

			$regime = $this->setTenue($accountingMode, $hasVat);
			$isCashReceipts = ($accountingMode === \financialYear\FinancialYear::CASH_RECEIPTS);

			$assets = [
				'terrain' => self::LAND + self::RESUMED,
				'bien neuf' => [],
			];

			if($isCashReceipts === FALSE) {

				$assets += [
					'bien amorti' => ['economicAmortization' => 12000.0] + self::RESUMED,
					'bien amorti à sa résiduelle' => ['economicAmortization' => 10000.0, 'residualValue' => 2000.0] + self::RESUMED,
					'bien au cumul trop haut' => ['economicAmortization' => 12000.0] + self::RESUMED,
					'bien à amortir d\'un centime' => ['economicAmortization' => 11999.99] + self::RESUMED,
					'bien sans rien à amortir' => ['residualValue' => 12000.0],
					'subvention reprise en entier' => self::GRANT + ['economicAmortization' => 12000.0] + self::RESUMED,
					'subvention en partie reprise' => self::GRANT + ['economicAmortization' => 6000.0] + self::RESUMED,
					'subvention sans plan' => self::GRANT + self::LAND + self::RESUMED,
				];

				$this->assertEquals([], array_diff_key(self::REFUSED, $assets), $regime.'chaque refus a sa fiche');

			}

			foreach($assets as $name => $values) {
				$assets[$name] = $this->createAsset($name, $values);
			}

			if($isCashReceipts === FALSE) {
				// Saisie avant que la valeur ne soit bornée par le cumul, que build() refuse désormais
				Asset::model()->update($assets['bien au cumul trop haut'], ['value' => 11000.0]);
			}

			foreach(['2025 ouvert', '2025 clos'] as $state) {

				if($state === '2025 clos') {
					$this->close();
				}

				$expected = array_map(fn(Asset $eAsset) => AssetLib::getById($eAsset['id'])->acceptUpdateAll(), $assets);

				foreach($assets as $name => $eAsset) {

					$value = AssetLib::getById($eAsset['id'])['value'];
					$refusal = $isCashReceipts ? NULL : (self::REFUSED[$name] ?? NULL);

					foreach([\journal\Operation::DEBIT => 1.0, \journal\Operation::CREDIT => 0.0] as $type => $gap) {

						$label = $regime.$state.', '.$name.', '.$type;
						$eOperation = $this->createOperation(($state === '2025 ouvert') ? '2025' : '2026', $eAsset['accountLabel'], $type, 1.0); // Le premier exercice ouvert

						$this->assertEquals(($refusal === NULL) ? [] : [$refusal], $this->attach($eOperation, $eAsset, 1.0, $label), $label.', le refus');
						$this->assertEquals(($refusal === NULL) ? $value + $gap : $value, AssetLib::getById($eAsset['id'])['value'], $label.', la valeur');

						if($refusal !== NULL) {
							$this->assertEquals($expected[$name], AssetLib::getById($eAsset['id'])->acceptUpdateAll(), $label.', la fiche reste comme elle était');
						}

					}

				}

				if($isCashReceipts === FALSE and $state === '2025 clos') {
					$this->assertEquals([FALSE, FALSE, FALSE], [$expected['bien à amortir d\'un centime'], $expected['bien amorti'], $expected['subvention reprise en entier']], $regime.'le bilan clos fige les biens et la subvention');
				}

				$proposed = array_keys(array_diff_key($assets, $isCashReceipts ? [] : self::REFUSED));

				foreach(array_unique(array_map(fn(Asset $eAsset) => $eAsset['accountLabel'], $assets)) as $accountLabel) {
					$this->assertEquals(
						array_values(array_filter($proposed, fn(string $name) => $assets[$name]['accountLabel'] === $accountLabel)),
						$this->search($accountLabel, $assets),
						$regime.$state.', les fiches proposées au '.$accountLabel
					);
				}

			}

		});

	}

	/**
	 * Un avoir de 2026 rattaché avant la clôture de 2025, qui ramène la valeur au cumul repris, puis dissocié après : la
	 * valeur remonte au-dessus du cumul, et la fiche reste figée.
	 */
	public function testAReleasedCreditNoteFreesNothing(): void {

		$this->eachRegime(function(string $accountingMode, bool $hasVat) {

			if($accountingMode === \financialYear\FinancialYear::CASH_RECEIPTS) {
				return; // Le livre n'arrête pas de bilan
			}

			$regime = $this->setTenue($accountingMode, $hasVat);
			$values = ['value' => 12001.0, 'economicAmortization' => 12000.0] + self::RESUMED;

			$cases = [
				'bien amorti' => $values,
				'subvention reprise' => self::GRANT + $values,
			];

			foreach($cases as $name => $input) {

				$eAsset = $this->createAsset($name, $input);
				$eOperation = $this->createOperation('2026', $eAsset['accountLabel'], \journal\Operation::CREDIT, 1.0);

				// Par la Lib : le lien seul compte ici, pas ce que le panneau accepte
				AssetLib::attach(new \journal\OperationAsset([
					'operation' => \journal\OperationLib::getById($eOperation['id']),
					'asset' => $eAsset,
					'amount' => 1.0,
					'mode' => \journal\OperationAsset::ADD,
				]));

				$cases[$name] = [$eAsset, $eOperation];

			}

			$this->close();

			foreach($cases as $name => [$eAsset, $eOperation]) {

				$read = function() use($eAsset): array {
					$eAssetRead = AssetLib::getById($eAsset['id']);
					return [$eAssetRead['value'], $eAssetRead->acceptUpdateAll()];
				};

				$this->assertEquals([12000.0, FALSE], $read(), $regime.$name.', la clôture fige la fiche');
				$this->assertEquals(\ReloadAction::class, $this->replay('unattach', ['id' => $eAsset['id'], 'operation' => $eOperation['id']])::class, $regime.$name.', l\'avoir se dissocie');
				$this->assertEquals([12001.0, FALSE], $read(), $regime.$name.', la fiche reste figée');

			}

		});

	}

	/** Une justification et un produit de cession ne changent pas la valeur : le bien amorti les reçoit toujours. */
	public function testAnAmortizedAssetIsStillJustified(): void {

		$this->eachRegime(function(string $accountingMode, bool $hasVat) {

			if($accountingMode === \financialYear\FinancialYear::CASH_RECEIPTS) {
				return; // Le livre n'amortit pas en comptabilité
			}

			$regime = $this->setTenue($accountingMode, $hasVat);
			$eAsset = $this->createAsset('bien amorti', ['economicAmortization' => 12000.0] + self::RESUMED);

			$this->assertEquals([], $this->attach($this->createOperation('2026', '21540000', \journal\Operation::DEBIT, 12000.0), $eAsset, 12000.0, $regime.'justification', \journal\OperationAsset::MATCH), $regime.'la justification passe');
			$this->assertEquals(12000.0, AssetLib::getById($eAsset['id'])['value'], $regime.'sans changer la valeur');

			// La fiche justifiée en entier n'a plus rien à recevoir : l'écart du bilan ne propose plus de rattacher un achat de son compte
			$eOperation = $this->createOperation('2026', '21540000', \journal\Operation::DEBIT, 1.0);
			$others = Asset::model()->whereAccountLabel('21540000')->whereId('!=', $eAsset['id'])->getColumn('id');

			if($others !== []) {
				Asset::model()->whereId('IN', $others)->update(['accountLabel' => '21550000']); // Les fiches du décor au même compte la recevraient
			}

			$read = fn() => new \ReflectionMethod(AssetLib::class, 'fillAttachable')->invoke(NULL, [['cOperation' => new \Collection([\journal\OperationLib::getByIdWithElements($eOperation['id'])])]])[0]['cOperation']->first()['isAttachable'];

			$this->assertFalse($read(), $regime.'le rattachement n\'est pas proposé');

			$this->createAsset('bien neuf', []);

			$this->assertTrue($read(), $regime.'un bien neuf au même compte le fait proposer');

		});

	}

	/** Les écritures que la page montre avec « Dissocier », parmi celles du cas. */
	private function getUnattachable(array $operations, Asset $eAsset): array {

		return array_keys(array_filter($operations, function(\journal\Operation $eOperation) use($eAsset) {

			$cOperationAsset = \journal\OperationLib::getByIdWithElements($eOperation['id'])['cOperationAsset'];

			$this->assertEquals([$eAsset['id']], $cOperationAsset->getColumnCollection('asset')->getIds(), 'l\'écriture porte son lien');

			return str_contains(new \journal\OperationReadUi()->assetList($cOperationAsset), '/asset/:unattach?');

		}));

	}

	/**
	 * Un terrain saisi avant la clôture de 2025, une dépense du dernier jour de 2025 et une du premier de 2026. Le bouton et
	 * l'envoi disent la même chose, et la valeur ne bouge que si l'envoi aboutit.
	 */
	public function testEachRegimeAComplementOfAClosedYearStays(): void {

		$this->eachRegime(function(string $accountingMode, bool $hasVat) {

			$regime = $this->setTenue($accountingMode, $hasVat);
			$isCashReceipts = ($accountingMode === \financialYear\FinancialYear::CASH_RECEIPTS);

			$all = ['dépense de 2025', 'dépense de 2026', 'justification de 2025'];
			$kept = ['dépense de 2026', 'justification de 2025'];

			foreach([
				'2025 ouvert' => [fn() => NULL, self::LAND, $all],
				'2025 clos' => [fn() => $this->close(), self::LAND, $isCashReceipts ? $all : $kept],
				'2025 clos, un bien neuf' => [fn() => $this->close(), [], $isCashReceipts ? $all : $kept],
				'2025 clos avant la saisie' => [function() {
					$this->close();
					Asset::model()->whereDescription('2025 clos avant la saisie')->update(['createdAt' => '2026-03-01 11:30:01']); // Après l'archive de clôture
				}, self::LAND, $all],
				'2025 rouvert' => [function() {
					$this->close();
					\financialYear\FinancialYearLib::reopen($this->findFinancialYearByYear('2025'));
				}, self::LAND, $all],
				'2025 clos par un fichier' => [fn() => $this->closeByImport(), self::LAND, $all],
				'2025 clos par un fichier, 2026 clos' => [function() {
					$this->closeByImport();
					$this->close('2026');
				}, self::LAND, $isCashReceipts ? $all : ['justification de 2025']],
				'2025 rouvert, 2026 clos' => [function() {
					$this->close();
					\financialYear\FinancialYearLib::reopen($this->findFinancialYearByYear('2025'));
					$this->close('2026');
				}, self::LAND, $isCashReceipts ? $all : ['justification de 2025']],
				'2025 rouvert, 2026 clos puis rouvert' => [function() {
					$this->close();
					\financialYear\FinancialYearLib::reopen($this->findFinancialYearByYear('2025'));
					$this->close('2026');
					\financialYear\FinancialYearLib::reopen($this->findFinancialYearByYear('2026'));
				}, self::LAND, $all],
			] as $state => [$prepare, $values, $expected]) {

				$label = $regime.$state;

				$this->setTenue($accountingMode, $hasVat);
				$eAsset = $this->createAsset($state, $values);

				$operations = [
					'dépense de 2025' => $this->createOperation('2025', $eAsset['accountLabel'], \journal\Operation::DEBIT, 500.0, '2025-12-31'),
					'dépense de 2026' => $this->createOperation('2026', $eAsset['accountLabel'], \journal\Operation::DEBIT, 300.0),
					'justification de 2025' => $this->createOperation('2025', $eAsset['accountLabel'], \journal\Operation::DEBIT, 40.0),
				];

				foreach($operations as $name => $eOperation) {

					if($name === 'dépense de 2026') {
						$this->attachBefore($eOperation, $eAsset);
						continue;
					}

					$mode = str_starts_with($name, 'justification') ? \journal\OperationAsset::MATCH : \journal\OperationAsset::ADD;
					$this->assertEquals([], $this->attach($eOperation, $eAsset, $eOperation['amount'], $label.', '.$name, $mode), $label.', '.$name.', rattachée');
				}

				$this->assertEquals(12800.0, AssetLib::getById($eAsset['id'])['value'], $label.', la valeur suit les deux dépenses');

				$prepare();

				$this->assertEquals($expected, $this->getUnattachable($operations, $eAsset), $label.', le bouton');

				$value = 12800.0;

				foreach($operations as $name => $eOperation) {

					$isAccepted = in_array($name, $expected);
					$thrown = $this->replay('unattach', ['id' => $eAsset['id'], 'operation' => $eOperation['id']]);

					if($isAccepted) {
						$value -= ['dépense de 2025' => 500.0, 'dépense de 2026' => 300.0][$name] ?? 0.0;
					}

					$this->assertEquals($isAccepted ? \ReloadAction::class : \NotExpectedAction::class, $thrown::class, $label.', '.$name.', l\'envoi : '.$this->describeThrown($thrown));
					$this->assertEquals($value, AssetLib::getById($eAsset['id'])['value'], $label.', '.$name.', la valeur');
					$this->assertEquals($isAccepted, \journal\OperationAssetLib::getByOperationAndAsset($eOperation, $eAsset)->empty(), $label.', '.$name.', le lien');

				}

			}

		});

	}

	/** L'exercice clos finit le 30 juin 2025 : la dépense du 30 reste, celle du 1er juillet, la même année civile, se dissocie. */
	public function testEachRegimeAShiftedYearKeepsOnlyItsOwnComplement(): void {

		$this->eachRegime(function(string $accountingMode, bool $hasVat) {

			$regime = $this->setTenue($accountingMode, $hasVat);

			$cFinancialYear = \financialYear\FinancialYearLib::getAll()->find(fn($e) => $e['startDate'] >= '2024-01-01');
			$dates = $cFinancialYear->getColumn('startDate', 'id');

			foreach($dates as $id => $startDate) {
				$year = (int)substr($startDate, 0, 4);
				\financialYear\FinancialYear::model()->whereId($id)->update(['startDate' => ($year - 1).'-07-01', 'endDate' => $year.'-06-30']);
			}

			\financialYear\FinancialYearLib::deleteCache($this->eStructure);

			$eAsset = $this->createAsset('terrain', ['acquisitionDate' => '2025-06-01', 'startDate' => '2025-06-01'] + self::LAND);

			$operations = [
				'dépense du 30 juin' => $this->createOperation('2024', $eAsset['accountLabel'], \journal\Operation::DEBIT, 500.0, '2025-06-30'),
				'dépense du 1er juillet' => $this->createOperation('2025', $eAsset['accountLabel'], \journal\Operation::DEBIT, 300.0, '2025-07-01'),
			];

			$this->assertEquals([], $this->attach($operations['dépense du 30 juin'], $eAsset, 500.0, $regime.'dépense du 30 juin'), $regime.'dépense du 30 juin, rattachée');
			$this->attachBefore($operations['dépense du 1er juillet'], $eAsset);

			$this->close('2024');

			$this->assertEquals(
				($accountingMode === \financialYear\FinancialYear::CASH_RECEIPTS) ? array_keys($operations) : ['dépense du 1er juillet'],
				$this->getUnattachable($operations, $eAsset),
				$regime.'le bouton'
			);

			foreach($dates as $id => $startDate) { // Le régime suivant attend l'année civile
				\financialYear\FinancialYear::model()->whereId($id)->update(['startDate' => $startDate, 'endDate' => substr($startDate, 0, 4).'-12-31']);
			}

			\financialYear\FinancialYearLib::deleteCache($this->eStructure);

		});

	}

}
?>
