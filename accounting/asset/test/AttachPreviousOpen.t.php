<?php
namespace asset;

require_once(LIME_DIRECTORY.'/base/structure/test/PageReplayFixture.php');

/**
 * Une fiche n'a qu'une valeur, que lisent le bilan et la dotation de chaque exercice. Une dépense de 2027 rattachée à un
 * bien de 2026 encore ouvert serait amortie dès 2026 : le rattachement est refusé et dit quoi faire, le panneau ne propose
 * pas la fiche, et 2026 ne se clôture pas tant qu'une écriture rattachée avant cette règle n'est pas dissociée.
 *
 * Structure F7 du décor, 2026 et 2027 ouverts et sans écriture, dans les quatre régimes. Le livre des recettes n'a ni bilan
 * ni dotation : rien n'y est refusé.
 *
 * Lancement : dev/test package=asset file=AttachPreviousOpen
 */
class AttachPreviousOpenTest extends \account\AccountingApiTest {

	use \structure\PageReplayFixture;

	const STRUCTURE = \structure\FixtureLib::F7;

	const DEBIT = \journal\Operation::DEBIT;
	const CREDIT = \journal\Operation::CREDIT;

	const LAND = ['accountNumber' => '211', 'accountLabel' => '21100000', 'economicMode' => Asset::WITHOUT, 'economicDuration' => NULL, 'fiscalMode' => Asset::WITHOUT, 'fiscalDuration' => NULL];
	const GRANT = ['accountNumber' => '131', 'accountLabel' => '13100000'];

	public function setUp(): void {

		parent::setUp();

		$this->setClock('2027-06-15 12:00:00');

		\user\ConnectionLib::setOnline(AssetFixtureTest::getUserByStructure($this->eStructure));

	}

	private function setTenue(string $accountingMode, bool $hasVat): string {

		$this->setRegime($accountingMode, $hasVat);

		\structure\StructureLib::loadAccountingApi(\structure\Structure::getConnected());

		$this->assertDecorPresent($this->readStatus() === \financialYear\FinancialYear::OPEN and $this->findFinancialYearByYear('2027')->isClosed() === FALSE, '2026 et 2027 de F7 ouverts');

		return self::getRegimeLabel($accountingMode, $hasVat);

	}

	/** Sans build() : le cas ne veut que l'état de l'exercice, sans les écritures ni les archives d'une clôture. */
	private function setStatus(string $status): void {

		\financialYear\FinancialYear::model()->update($this->findFinancialYearByYear('2026'), ['status' => $status]);
		\financialYear\FinancialYearLib::deleteCache($this->eStructure);

	}

	private function countWritten(): array {

		$eFinancialYear = $this->findFinancialYearByYear('2026');

		return [
			\journal\Operation::model()->whereFinancialYear($eFinancialYear)->count(),
			Amortization::model()->whereFinancialYear($eFinancialYear)->count(),
		];

	}

	private function createAsset(string $description, array $values = [], string $year = '2026'): Asset {
		return AssetFixtureTest::asset($this->findFinancialYearByYear($year), $values + ['acquisitionVat' => FALSE, 'value' => 12000.0, 'description' => $description]);
	}

	private function createOperation(string $year, string $accountLabel, string $type, float $amount = 1200.0, bool $isOpening = FALSE, ?string $hash = NULL): \journal\Operation {

		$eFinancialYear = $this->findFinancialYearByYear($year);

		$eOperation = \journal\OperationLib::createFromValues([
			'financialYear' => $eFinancialYear['id'],
			'date' => $eFinancialYear['startDate'],
			'accountNumber' => mb_substr($accountLabel, 0, 3),
			'accountLabel' => $accountLabel,
			'journalCode' => \journal\JournalCodeLib::askByCode(\journal\JournalSetting::JOURNAL_CODE_OD)['id'],
			'hash' => $hash ?? \journal\OperationLib::generateHash(\journal\JournalSetting::HASH_LETTER_WRITE),
			'description' => 'Complément de '.$year,
			'type' => $type,
			'amount' => $amount,
		]);

		if($isOpening) {
			// Le report que l'import d'un FEC marque, et que createFromValues() ne reçoit pas
			\journal\Operation::model()->update($eOperation, ['isOpening' => TRUE]);
		}

		return $eOperation;

	}

	private function replay(string $request, string $name, string $method, array $input, array $address = [], ?\stdClass $data = NULL): \Throwable {

		return $this->replayPage(
			$request, $name, $method, AssetFixtureTest::getUserByStructure($this->eStructure),
			$input + ['structure' => $this->eStructure['id']],
			address: $address + ['financialYear' => $this->findFinancialYearByYear('2027')['id']],
			data: $data
		);

	}

	/** Les refus de l'envoi du panneau, avec leur texte. Une liste vide quand il aboutit. */
	private function attach(\journal\Operation $eOperation, Asset $eAsset, string $label, string $mode = \journal\OperationAsset::ADD): array {

		$thrown = $this->replay('asset/index', 'doAttach', 'POST', ['id' => $eOperation['id'], 'mode' => $mode, 'asset' => $eAsset['id'], 'amount' => $eOperation['amount']]);

		if($thrown instanceof \FailAction) {
			return array_column($thrown->getFailWatch()->format(), 1, 0);
		}

		$this->assertEquals(\ReloadAction::class, $thrown::class, $label.', l\'envoi aboutit : '.$this->describeThrown($thrown));

		return [];

	}

	/** Le rattachement d'avant ce refus : le lien et la valeur que le même geste écrivait. */
	private function attachBefore(\journal\Operation $eOperation, Asset $eAsset): void {

		AssetLib::attach(new \journal\OperationAsset([
			'operation' => \journal\OperationLib::getById($eOperation['id']),
			'asset' => $eAsset,
			'amount' => $eOperation['amount'],
			'mode' => \journal\OperationAsset::ADD,
		]));

	}

	private function isProposed(\journal\Operation $eOperation, Asset $eAsset): bool {

		$data = new \stdClass();
		$this->replay('asset/index', 'query', 'POST', ['mode' => \journal\OperationAsset::ADD, 'operation' => $eOperation['id'], 'query' => ''], ['accountLabel' => $eOperation['accountLabel'], 'action' => 'attach'], $data);

		return in_array($eAsset['id'], $data->cAsset->getIds());

	}

	private function getValue(Asset $eAsset): float {
		return (float)AssetLib::getById($eAsset['id'])['value'];
	}

	/** Chaque refus dit son geste et nomme 2026. Rien n'est écrit, et la fiche n'est pas proposée. */
	public function testEachRegimeTheExpenseOfTheNextYearIsRefused(): void {

		$cases = [
			'dépense sur un bien' => [[], '21540000', self::DEBIT, 'Créez une fiche pour cette dépense, avec la durée qui reste au bien'],
			'dépense sur un bien mis en service en 2027' => [['startDate' => '2027-02-01'], '21540000', self::DEBIT, 'Clôturez d\'abord cet exercice'],
			'avoir sur un bien mis en service en 2027' => [['startDate' => '2027-02-01'], '21540000', self::CREDIT, 'Clôturez d\'abord cet exercice'],
			'charge sur un bien' => [[], '60630000', self::DEBIT, 'Passez-la à un compte d\'immobilisation'],
			'avoir sur un bien' => [[], '21540000', self::CREDIT, 'Si l\'avoir est daté de 2026, supprimez cette écriture, saisissez-la à la date de l\'avoir et rattachez-la à la fiche du bien.'],
			'dépense sur un terrain' => [self::LAND, '21100000', self::DEBIT, 'Clôturez d\'abord cet exercice'],
			'avoir sur un terrain' => [self::LAND, '21100000', self::CREDIT, 'Clôturez d\'abord cet exercice'],
			'versement d\'une subvention' => [self::GRANT, '13100000', self::CREDIT, 'Créez une fiche pour ce versement'],
			'reversement d\'une subvention' => [self::GRANT, '13100000', self::DEBIT, 'Cette écriture compterait déjà dans l\'exercice 2026, qui est encore ouvert.'],
		];

		$this->eachRegime(function(string $accountingMode, bool $hasVat) use($cases) {

			$regime = $this->setTenue($accountingMode, $hasVat);
			$isCashReceipts = ($accountingMode === \financialYear\FinancialYear::CASH_RECEIPTS);

			foreach($cases as $name => [$values, $accountLabel, $type, $gesture]) {

				if($isCashReceipts and str_starts_with($accountLabel, '21') === FALSE) {
					continue; // Le livre ne rattache que l'achat d'un bien, à son compte
				}

				$label = $regime.$name;
				$eAsset = $this->createAsset($name, $values);
				$eOperation = $this->createOperation('2027', $accountLabel, $type);

				$this->assertEquals($isCashReceipts, $this->isProposed($eOperation, $eAsset), $label.', la fiche proposée');

				$refusals = $this->attach($eOperation, $eAsset, $label);

				if($isCashReceipts) {

					$this->assertEquals([], $refusals, $label.', accepté');
					$this->assertEquals(($type === self::DEBIT) ? 13200.0 : 10800.0, $this->getValue($eAsset), $label.', la valeur suit l\'écriture');

				} else {

					$this->assertEquals(['OperationAsset::operation.previousOpen'], array_keys($refusals), $label.', refusé');
					$this->assertTrue(str_contains($refusals['OperationAsset::operation.previousOpen'] ?? '', $gesture), $label.', le geste, lu '.json_encode($refusals, JSON_UNESCAPED_UNICODE));
					$this->assertTrue(str_contains($refusals['OperationAsset::operation.previousOpen'] ?? '', 'l\'exercice 2026, qui est encore ouvert'), $label.', l\'exercice');
					$this->assertEquals($name === 'avoir sur un bien', str_contains($refusals['OperationAsset::operation.previousOpen'] ?? '', 'supprimez cette écriture'), $label.', seul l\'avoir est à remplacer');
					$this->assertEquals(12000.0, $this->getValue($eAsset), $label.', la valeur reste');
					$this->assertTrue(\journal\OperationAssetLib::getByOperationAndAsset($eOperation, $eAsset)->empty(), $label.', aucun lien');

				}

			}

		});

	}

	/** Ce que 2026 encore ouvert n'empêche pas : le panneau propose la fiche et l'envoi l'accepte. */
	public function testEachRegimeOtherwiseTheExpenseIsAttached(): void {

		$this->eachRegime(function(string $accountingMode, bool $hasVat) {

			$regime = $this->setTenue($accountingMode, $hasVat);

			$accept = function(string $name, Asset $eAsset, \journal\Operation $eOperation, float $expected) use($regime): void {

				$this->assertTrue($this->isProposed($eOperation, $eAsset), $regime.$name.', la fiche proposée');
				$this->assertEquals([], $this->attach($eOperation, $eAsset, $regime.$name), $regime.$name.', rattachée');
				$this->assertEquals($expected, $this->getValue($eAsset), $regime.$name.', la valeur');

			};

			$accept('dépense de 2026', $this->createAsset('bien'), $this->createOperation('2026', '21540000', self::DEBIT), 13200.0);
			$accept('bien acquis en 2027', $this->createAsset('bien', year: '2027'), $this->createOperation('2027', '21540000', self::DEBIT), 13200.0);
			$accept('à-nouveaux', $this->createAsset('bien'), $this->createOperation('2027', '21540000', self::DEBIT, isOpening: TRUE), 13200.0);

			// Le bien livré en 2026 et facturé en 2027 : son achat fait toute sa valeur, et un solde le suit
			$eAsset = $this->createAsset('facturé après la livraison', ['value' => 1200.0]);
			$this->link($this->createOperation('2027', '21540000', self::DEBIT), $eAsset);
			$accept('solde d\'un bien facturé après sa livraison', $eAsset, $this->createOperation('2027', '21540000', self::DEBIT, 100.0), 1300.0);

			$eAsset = $this->createAsset('bien');
			$this->assertEquals([], $this->attach($this->createOperation('2027', '21540000', self::DEBIT, 12000.0), $eAsset, $regime.'justification', \journal\OperationAsset::MATCH), $regime.'une justification passe');
			$this->assertEquals(12000.0, $this->getValue($eAsset), $regime.'une justification ne change pas la valeur');

			if($accountingMode === \financialYear\FinancialYear::ACCOUNTING) {
				$accept('immobilisation en cours', $this->createAsset('en cours', ['accountNumber' => '231', 'accountLabel' => '23100000', 'startDate' => NULL, 'acquisitionDate' => NULL] + self::LAND), $this->createOperation('2027', '23100000', self::DEBIT), 13200.0);
			}

			$this->setStatus(\financialYear\FinancialYear::CLOSE);

			foreach(['terrain' => self::LAND, 'bien sans dotation' => []] as $name => $values) {

				$accountLabel = $values['accountLabel'] ?? '21540000';
				$accept($name.', 2026 clos', $this->createAsset($name, $values + ['acquisitionDate' => '2026-03-01', 'startDate' => '2027-01-01']), $this->createOperation('2027', $accountLabel, self::DEBIT), 13200.0);

			}

			$this->setStatus(\financialYear\FinancialYear::OPEN);

		});

	}

	/** Le lien d'une écriture qui porte déjà la valeur saisie sur la fiche, comme les titres reçus en paiement d'un apport. */
	private function link(\journal\Operation $eOperation, Asset $eAsset): void {

		$eOperationAsset = new \journal\OperationAsset(['operation' => $eOperation, 'asset' => $eAsset, 'amount' => $eOperation['amount'], 'mode' => \journal\OperationAsset::ADD]);

		\journal\OperationAsset::model()->insert($eOperationAsset);

	}

	/** 2025 et 2026 ouverts : le refus nomme 2026, que la personne ne clôture qu'après 2025. */
	public function testTheLatestOpenYearIsNamed(): void {

		$regime = $this->setTenue(\financialYear\FinancialYear::ACCOUNTING, TRUE);

		$eFinancialYear = $this->findFinancialYearByYear('2026');

		$eFinancialYearPrevious = new \financialYear\FinancialYear($eFinancialYear->extracts(['accountingMode', 'accountingType', 'taxSystem', 'legalCategory', 'plan', 'vatSystem', 'vatFrequency']) + [
			'startDate' => '2025-01-01',
			'endDate' => '2025-12-31',
			'status' => \financialYear\FinancialYear::OPEN,
		]);

		\financialYear\FinancialYear::model()->insert($eFinancialYearPrevious);
		\financialYear\FinancialYearLib::deleteCache($this->eStructure);

		$eAsset = $this->createAsset('terrain de 2025', self::LAND, year: '2025');

		foreach(['2027' => '2026', '2026' => '2025'] as $year => $named) {

			$refusals = $this->attach($this->createOperation((string)$year, '21100000', self::DEBIT), $eAsset, $regime.$year);

			$this->assertTrue(str_contains($refusals['OperationAsset::operation.previousOpen'] ?? '', 'l\'exercice '.$named.', qui est encore ouvert'), $regime.'une dépense de '.$year.' nomme '.$named.', lu '.json_encode($refusals, JSON_UNESCAPED_UNICODE));

		}

		// À la clôture de 2025, un bien mis en service en 2026 : 2026 l'amortira avant que la dépense de 2027 puisse y revenir
		$eAsset = $this->createAsset('en service en 2026', ['acquisitionDate' => '2025-06-01', 'startDate' => '2026-02-01']);
		$this->attachBefore($this->createOperation('2027', '21540000', self::DEBIT), $eAsset);

		$html = $this->renderCheck($this->readCheck('2025'));

		$this->assertEquals([1, 0], [substr_count($html, 'Créez une fiche pour cette dépense.'), substr_count($html, 'de nouveau après la clôture')], $regime.'la clôture de 2025 demande une fiche, lu '.$html);

	}

	/**
	 * Six écritures de 2027 rattachées avant ce refus. En comptabilité, le point les nomme toutes, l'envoi de la clôture est
	 * refusé pour cette seule cause et n'écrit rien. Dissociées, avoir compris, 2026 se clôture et ne dote que 2026.
	 */
	public function testEachRegimeTheClosingWaitsForTheUnattach(): void {

		$cases = [
			'dépense' => [[], '21540000', self::DEBIT],
			'charge' => [[], '60630000', self::DEBIT],
			'avoir' => [[], '21540000', self::CREDIT],
			'terrain' => [self::LAND, '21100000', self::DEBIT],
			'mis en service en 2027' => [['startDate' => '2027-02-01'], '21540000', self::DEBIT],
			'subvention' => [self::GRANT, '13100000', self::CREDIT],
		];

		$this->eachRegime(function(string $accountingMode, bool $hasVat) use($cases) {

			$regime = $this->setTenue($accountingMode, $hasVat);
			$isCashReceipts = ($accountingMode === \financialYear\FinancialYear::CASH_RECEIPTS);

			$assets = $operations = [];

			foreach($cases as $name => [$values, $accountLabel, $type]) {

				if($isCashReceipts and str_starts_with($accountLabel, '21') === FALSE) {
					continue;
				}

				$assets[$name] = $this->createAsset($name, $values);
				$operations[$name] = $this->createOperation('2027', $accountLabel, $type);
				$this->attachBefore($operations[$name], $assets[$name]);

			}

			$ids = array_map(fn(\journal\Operation $e) => $e['id'], array_values($operations));

			$eFinancialYear = $this->findFinancialYearByYear('2026');
			$written = $this->countWritten();

			$check = $this->readCheck();

			if($isCashReceipts) {

				$this->assertEquals(NULL, $check, $regime.'aucun point');

			} else {

				$this->assertEquals(\financialYear\ClosingLib::STATUS_BLOCKING, $check['status'] ?? NULL, $regime.'le point bloque');
				$this->assertEquals($ids, $this->getOperationIds($check), $regime.'il nomme chaque écriture');

				$html = $this->renderCheck($check);

				foreach($operations as $name => $eOperation) {
					$this->assertEquals(1, substr_count($html, 'href="'.\journal\OperationUi::url($eOperation).'"'), $regime.$name.', un lien vers l\'écriture');
				}

				// Le geste de chacune, et la durée une seule fois
				$this->assertEquals([
					'Créez une fiche pour cette dépense.' => 1,
					'Passez cette dépense à un compte d\'immobilisation, puis créez une fiche.' => 1,
					'Si l\'avoir est daté de 2026, supprimez cette écriture, saisissez-la à la date de l\'avoir et rattachez-la à la fiche du bien.' => 1,
					'Rattachez l\'écriture de nouveau après la clôture de 2026.' => 2,
					'Créez une fiche pour ce versement.' => 1,
					'la durée d\'amortissement qui reste au bien' => 1,
				], $this->countGestures($html), $regime.'les gestes');

				$thrown = $this->close();

				$this->assertTrue($thrown instanceof \FailAction, $regime.'la clôture est refusée : '.$this->describeThrown($thrown));
				$this->assertEquals(['FinancialYear::notClosedAssetAddedLater'], ($thrown instanceof \FailAction) ? array_column($thrown->getFailWatch()->get(), 1) : [], $regime.'pour cette seule cause');
				$this->assertEquals([$written, \financialYear\FinancialYear::OPEN], [$this->countWritten(), $this->readStatus()], $regime.'rien n\'est écrit');

				foreach($operations as $name => $eOperation) {

					$thrown = $this->replay('asset/index', 'unattach', 'POST', ['id' => $assets[$name]['id'], 'operation' => $eOperation['id']]);

					$this->assertEquals(\ReloadAction::class, $thrown::class, $regime.$name.', dissociée : '.$this->describeThrown($thrown));
					$this->assertEquals(12000.0, $this->getValue($assets[$name]), $regime.$name.', la valeur revient');

				}

				$this->assertEquals(NULL, $this->readCheck(), $regime.'le point disparait');

			}

			$thrown = $this->close();

			$this->assertEquals([\RedirectAction::class, \financialYear\FinancialYear::CLOSE], [$thrown::class, $this->readStatus()], $regime.'la clôture passe : '.$this->describeThrown($thrown));
			$this->assertEquals($isCashReceipts ? [] : [2400.0], $this->getAmortizations($assets['dépense'], $eFinancialYear), $regime.'la dotation du bien, sur 12 000');
			$this->assertEquals($isCashReceipts ? [] : [2400.0], $this->getAmortizations($assets['avoir'], $eFinancialYear), $regime.'la dotation du bien à l\'avoir');

			if($isCashReceipts === FALSE) {

				// 2026 clos, ce que le point annonce : le terrain et le bien pas encore en service reprennent leur dépense, le bien
				// doté demande toujours une fiche
				foreach(['terrain', 'mis en service en 2027'] as $name) {
					$this->assertEquals([], $this->attach($operations[$name], $assets[$name], $regime.$name.', 2026 clos'), $regime.$name.', 2026 clos');
				}

				$this->assertEquals(['OperationAsset::asset.canAttach'], array_keys($this->attach($operations['dépense'], $assets['dépense'], $regime.'bien doté')), $regime.'bien doté');

			}

			$this->tearDown(); // Chaque régime clôture le même exercice
			$this->setUp();

		});

	}

	/** Ce que la clôture laisse passer : les écritures que la règle ne vise pas, et celles qui ne se dissocient plus. */
	public function testTheClosingLeavesTheOthers(): void {

		$regime = $this->setTenue(\financialYear\FinancialYear::ACCOUNTING, TRUE);

		$link = function(string $name, string $year, array $values = [], bool $isOpening = FALSE, ?string $assetYear = NULL): Asset {

			$eAsset = $this->createAsset($name, $values, $assetYear ?? '2026');
			$eOperation = $this->createOperation($year, $eAsset['accountLabel'], self::DEBIT, isOpening: $isOpening);

			$this->createOperation($year, '40400000', self::CREDIT, hash: $eOperation['hash']); // 2026 ne se clôture qu'équilibré
			$this->attachBefore($eOperation, $eAsset);

			return $eAsset;

		};

		$link('dépense de 2026', '2026');
		$link('bien acquis en 2027', '2027', assetYear: '2027');
		$link('à-nouveaux', '2027', isOpening: TRUE);

		$this->link($this->createOperation('2027', '21540000', self::DEBIT), $this->createAsset('facturé après la livraison', ['value' => 1200.0]));

		// Une vente de 2027 dote 2026 : la dépense ne se dissocie plus, et refuser la clôture serait sans issue
		$eAssetAmortized = $link('bien doté', '2027');
		$eAmortization = new Amortization(['asset' => $eAssetAmortized, 'amount' => 2640.0, 'type' => Amortization::ECONOMIC, 'date' => '2026-12-31', 'financialYear' => $this->findFinancialYearByYear('2026')]);
		Amortization::model()->insert($eAmortization);

		Asset::model()->update($link('terrain vendu', '2027', self::LAND), ['status' => Asset::SOLD, 'endedDate' => '2027-03-01']);

		$this->assertEquals(NULL, $this->readCheck(), $regime.'aucun point');

		// Le témoin : la même lecture trouve la dépense de 2027
		$eAsset = $link('bien', '2027');

		$this->assertEquals([$eAsset['id']], $this->readCheck()['cOperationAssetLater']->getColumnCollection('asset')->getIds(), $regime.'le point ne nomme que la dépense de 2027');

		$this->replay('asset/index', 'unattach', 'POST', ['id' => $eAsset['id'], 'operation' => $this->readCheck()['cOperationAssetLater']->first()['operation']['id']]);

		$thrown = $this->close();

		$this->assertEquals(\financialYear\FinancialYear::CLOSE, $this->readStatus(), $regime.'la clôture passe : '.$this->describeThrown($thrown));

	}

	/**
	 * 2026 clos, un terrain et un bien pas encore en service reçoivent une dépense de 2027, comme le refus le demande. La
	 * page de clôture de 2026 ne demande pas de la défaire. 2026 rouvert, elle ne retient pas la refermeture, qui n'écrit
	 * pas de dotation.
	 */
	public function testTheReclosingKeepsWhatTheClosedYearAccepted(): void {

		$regime = $this->setTenue(\financialYear\FinancialYear::ACCOUNTING, FALSE);

		$eAsset = $this->createAsset('terrain', self::LAND);
		$eAssetLater = $this->createAsset('mis en service en 2027', ['startDate' => '2027-02-01']);
		$thrown = $this->close();

		$this->assertEquals(\financialYear\FinancialYear::CLOSE, $this->readStatus(), $regime.'2026 se clôture : '.$this->describeThrown($thrown));
		$this->assertEquals([], $this->attach($this->createOperation('2027', '21100000', self::DEBIT), $eAsset, $regime.'dépense'), $regime.'la dépense se rattache');
		$this->assertEquals([], $this->attach($this->createOperation('2027', '21540000', self::DEBIT), $eAssetLater, $regime.'dépense, mis en service en 2027'), $regime.'mis en service en 2027, la dépense se rattache');

		$request = ['id' => $this->findFinancialYearByYear('2026')['id']];
		$warnings = [];

		set_error_handler(function(int $level, string $message) use(&$warnings): bool {
			$warnings[] = $message;
			return TRUE;
		});

		try {
			$html = $this->renderReplayed($this->replay('financialYear/index', 'close', 'GET', $request), 'financialYear/index', 'close');
		} finally {
			restore_error_handler();
		}

		$this->assertEquals([[], NULL], [$warnings, $this->readCheck()], $regime.'2026 clos, ni point ni avertissement');
		$this->assertFalse(str_contains($html, 'trop tôt'), $regime.'2026 clos, la page ne demande pas de dissocier');

		\financialYear\FinancialYearLib::reopen($this->findFinancialYearByYear('2026'));

		$this->assertEquals(NULL, $this->readCheck(), $regime.'2026 rouvert, aucun point');

		$html = $this->renderReplayed($this->replay('financialYear/index', 'close', 'GET', $request), 'financialYear/index', 'close');

		$this->assertEquals(1, preg_match('#<button[^>]*data-waiter="Refermeture[^>]*>#', $html, $match), $regime.'le bouton « Refermer »');
		$this->assertFalse(str_contains($match[0] ?? 'disabled', 'disabled'), $regime.'il est actif, lu '.($match[0] ?? ''));

		$thrown = $this->replay('financialYear/index', 'doReclose', 'POST', $request);

		$this->assertEquals([\financialYear\FinancialYear::CLOSE, 13200.0], [$this->readStatus(), $this->getValue($eAsset)], $regime.'2026 se referme, la valeur reste : '.$this->describeThrown($thrown));

		// Le témoin : la même dépense retient un exercice jamais clos
		\financialYear\FinancialYear::model()->update($this->findFinancialYearByYear('2026'), ['status' => \financialYear\FinancialYear::OPEN, 'closeDate' => NULL]);
		\financialYear\FinancialYearLib::deleteCache($this->eStructure);

		$this->assertEquals(2, $this->readCheck()['weight'] ?? 0, $regime.'jamais clos, le point nomme les deux dépenses');

	}

	/**
	 * 2027 clos, comme par le fichier d'un FEC : ses écritures ne se corrigent plus et ne se rattachent plus en dépense
	 * complémentaire. Le point demande de le rouvrir, et ce geste aboutit. Une fiche se crée sans cela.
	 */
	public function testAClosedYearIsToReopen(): void {

		$regime = $this->setTenue(\financialYear\FinancialYear::ACCOUNTING, FALSE);

		$cases = [
			'terrain' => [self::LAND, '21100000', self::DEBIT],
			'mis en service en 2027' => [['startDate' => '2027-02-01'], '21540000', self::DEBIT],
			'charge' => [[], '60630000', self::DEBIT],
			'avoir' => [[], '21540000', self::CREDIT],
			'dépense' => [[], '21540000', self::DEBIT],
		];

		$assets = [];
		$operations = [];

		foreach($cases as $name => [$properties, $accountLabel, $type]) {
			$assets[$name] = $this->createAsset($name, $properties);
			$operations[$name] = $this->createOperation('2027', $accountLabel, $type);
			$this->attachBefore($operations[$name], $assets[$name]);
		}

		\financialYear\FinancialYear::model()->update($this->findFinancialYearByYear('2027'), ['status' => \financialYear\FinancialYear::CLOSE, 'closeDate' => '2027-06-01']);
		\financialYear\FinancialYearLib::deleteCache($this->eStructure);

		$html = $this->renderCheck($this->readCheck());
		$reattach = 'Après la clôture de 2026, rouvrez l\'exercice 2027 pour rattacher l\'écriture de nouveau.';
		$correct = 'Rouvrez l\'exercice 2027 pour corriger cette écriture.';

		$this->assertEquals([2, 2, 1], [substr_count($html, $reattach), substr_count($html, $correct), substr_count($html, 'Créez une fiche pour cette dépense.')], $regime.'les gestes, lu '.$html);

		foreach(['de nouveau après la clôture', 'Passez cette dépense', 'supprimez cette écriture'] as $impossible) {
			$this->assertFalse(str_contains($html, $impossible), $regime.'aucun geste impossible, « '.$impossible.' »');
		}

		foreach($cases as $name => $case) {
			$thrown = $this->replay('asset/index', 'unattach', 'POST', ['id' => $assets[$name]['id'], 'operation' => $operations[$name]['id']]);
			$this->assertEquals(\ReloadAction::class, $thrown::class, $regime.$name.' se dissocie : '.$this->describeThrown($thrown));
		}

		$this->close();

		$this->assertEquals(\financialYear\FinancialYear::CLOSE, $this->readStatus(), $regime.'2026 se clôture');
		$this->assertEquals(['OperationAsset::operation.closedAdd'], array_keys($this->attach($operations['terrain'], $assets['terrain'], $regime.'2027 clos')), $regime.'2027 clos, la dépense ne revient pas');

		$this->assertTrue($this->findFinancialYearByYear('2027')->acceptReOpen(), $regime.'2027 se rouvre');
		\financialYear\FinancialYearLib::reopen($this->findFinancialYearByYear('2027'));

		foreach(['terrain', 'mis en service en 2027'] as $name) {
			$this->assertEquals([], $this->attach($operations[$name], $assets[$name], $regime.$name.', 2027 rouvert'), $regime.$name.', 2027 rouvert, la dépense revient');
		}

	}

	/**
	 * L'avoir de 2027 daté de 2026 : le point et le refus du rattachement ne demandent de le supprimer que si la suppression
	 * est ouverte et si aucune opération bancaire ne garde sa date. Le geste demandé aboutit, et la fiche reprend l'avoir.
	 */
	public function testTheReductionIsReplacedOnlyWhenItCanBe(): void {

		$gesture = 'Si l\'avoir est daté de 2026, supprimez cette écriture, saisissez-la à la date de l\'avoir et rattachez-la à la fiche du bien.';

		$states = [
			'modifiable' => [TRUE, fn(\journal\Operation $eOperation) => NULL],
			'bien repris, déjà amorti ailleurs' => [TRUE, fn(\journal\Operation $eOperation) => NULL, ['acquisitionDate' => '2024-01-01', 'startDate' => '2024-01-01', 'resumeDate' => '2026-01-01', 'economicAmortization' => 4800.0]],
			'validé' => [FALSE, fn(\journal\Operation $eOperation) => \journal\Operation::model()->whereHash($eOperation['hash'])->update(['number' => 990001])],
			'déclaré' => [FALSE, fn(\journal\Operation $eOperation) => \journal\Operation::model()->whereHash($eOperation['hash'])->update(['vatDeclaration' => 990001])],
			'relié à la banque' => [FALSE, fn(\journal\Operation $eOperation) => $this->linkCashflow($eOperation)],
			'importé d\'un cahier de caisse' => [FALSE, fn(\journal\Operation $eOperation) => $this->linkCash($eOperation)],
			'importé d\'une facture' => [FALSE, fn(\journal\Operation $eOperation) => NULL, [], \journal\JournalSetting::HASH_LETTER_IMPORT_SELLING],
			'repris d\'un FEC' => [TRUE, fn(\journal\Operation $eOperation) => NULL, [], \journal\JournalSetting::HASH_LETTER_FEC_IMPORT],
		];

		foreach([TRUE, FALSE] as $hasVat) {

			$regime = $this->setTenue(\financialYear\FinancialYear::ACCOUNTING, $hasVat);

			foreach($states as $state => $case) {

				[$isProposed, $set] = $case;

				$label = $regime.$state;
				$eAsset = $this->createAsset($state, $case[2] ?? []);
				$eOperation = $this->createOperation('2027', '21540000', self::CREDIT, hash: \journal\OperationLib::generateHash($case[3] ?? \journal\JournalSetting::HASH_LETTER_WRITE));
				$this->createOperation('2027', '40400000', self::DEBIT, hash: $eOperation['hash']);
				$set($eOperation);

				$refusal = $this->attach($eOperation, $eAsset, $label)['OperationAsset::operation.previousOpen'] ?? '';

				$this->assertTrue(str_starts_with($refusal, 'Cette écriture compterait déjà dans l\'exercice 2026, qui est encore ouvert.'), $label.', le refus dit sa raison, lu '.$refusal);
				$this->assertEquals($isProposed, str_contains($refusal, $gesture), $label.', le geste du refus');

				$this->attachBefore($eOperation, $eAsset);

				$html = $this->renderCheck($this->readCheck());

				$this->assertEquals([1, $isProposed ? 1 : 0], [substr_count($html, 'href="'.\journal\OperationUi::url($eOperation).'"'), substr_count($html, $gesture)], $label.', le point nomme l\'écriture et son geste, lu '.$html);
				$this->assertEquals($isProposed ? 1 : 0, substr_count($html, '<br />'), $label.', aucune ligne vide');

				$this->replay('asset/index', 'unattach', 'POST', ['id' => $eAsset['id'], 'operation' => $eOperation['id']]);

				// Daté de 2026, l'avoir est refusé dans tous les cas : seule la suppression le change d'exercice
				$this->replay('journal/operation', 'doUpdate', 'POST', $this->getDatedInput($eOperation, '2026-12-20'));
				$this->assertEquals('2027-01-01', \journal\Operation::model()->select('date')->whereId($eOperation['id'])->getValue('date'), $label.', la date ne passe pas à 2026');

				if($isProposed) {

					$thrown = $this->replay('journal/operation', 'doDelete', 'POST', ['id' => $eOperation['id']]);
					$this->assertEquals(0, \journal\Operation::model()->whereHash($eOperation['hash'])->count(), $label.', supprimé : '.$this->describeThrown($thrown));

					$eOperationNew = $this->createOperation('2026', '21540000', self::CREDIT);
					$this->assertEquals([], $this->attach($eOperationNew, $eAsset, $label.' en 2026'), $label.', l\'avoir de 2026 se rattache');
					$this->assertEquals(10800.0, $this->getValue($eAsset), $label.', la fiche baisse une fois');

				}

				$this->assertEquals(NULL, $this->readCheck(), $label.', le point disparait');

			}

			$this->tearDown();
			$this->setUp();

		}

	}

	/** Une ligne de cahier importée, sans le Lib : seul l'import pose `accountingHash`. */
	private function linkCash(\journal\Operation $eOperation): void {

		$eMethod = new \payment\Method(['structure' => $this->eStructure, 'fqn' => NULL, 'name' => 'Espèces '.uniqid(), 'online' => FALSE, 'status' => \payment\Method::ACTIVE]);
		\payment\MethodLib::create($eMethod);

		$eRegister = new \cash\Register(['paymentMethod' => $eMethod, 'hasAccounts' => FALSE, 'accountNumber' => NULL, 'bankAccountNumber' => NULL]);
		\cash\RegisterLib::create($eRegister);

		$eCash = new \cash\Cash([
			'register' => $eRegister,
			'date' => '2027-01-01',
			'type' => \cash\Cash::CREDIT,
			'source' => \cash\Cash::OTHER,
			'amountIncludingVat' => $eOperation['amount'],
			'status' => \cash\Cash::VALID,
			'accountingHash' => $eOperation['hash'],
		]);

		\cash\Cash::model()->insert($eCash);

	}

	private function linkCashflow(\journal\Operation $eOperation): void {

		$eBankAccount = \bank\BankFixtureTest::createBankAccount();

		$eCashflow = new \bank\Cashflow([
			'import' => \bank\BankFixtureTest::createImport($eBankAccount),
			'date' => '2027-01-01',
			'type' => \bank\Cashflow::CREDIT,
			'amount' => $eOperation['amount'],
			'memo' => 'Remboursement du fournisseur',
			'status' => \bank\Cashflow::WAITING,
			'cashStatus' => \bank\Cashflow::WAITING,
		]);

		\bank\CashflowLib::create($eCashflow);

		$eCashflow['account'] = $eBankAccount;
		\bank\Cashflow::model()->select('account')->update($eCashflow);

		\journal\OperationCashflowLib::create(new \journal\OperationCashflow(['operation' => $eOperation, 'cashflow' => $eCashflow, 'hash' => $eOperation['hash'], 'amount' => $eOperation['amount']]));

	}

	/** L'envoi du formulaire de modification, pour la seule ligne du bien. */
	private function getDatedInput(\journal\Operation $eOperation, string $date): array {

		return [
			'hash' => $eOperation['hash'], 'financialYear' => $this->findFinancialYearByYear('2027')['id'], 'cashflow' => '',
			'journalCode' => \journal\JournalCodeLib::askByCode(\journal\JournalSetting::JOURNAL_CODE_OD)['id'],
			'id' => [$eOperation['id']], 'date' => [$date], 'accountNumber' => ['215'], 'accountLabel' => ['21540000'],
			'description' => ['Avoir du fournisseur'], 'document' => [''], 'thirdParty' => [''], 'type' => [self::CREDIT],
			'amount' => [$eOperation['amount']], 'vatRate' => ['0'], 'vatValue' => ['0'],
		];

	}

	private function countGestures(string $html): array {

		$gestures = [
			'Créez une fiche pour cette dépense.',
			'Passez cette dépense à un compte d\'immobilisation, puis créez une fiche.',
			'Si l\'avoir est daté de 2026, supprimez cette écriture, saisissez-la à la date de l\'avoir et rattachez-la à la fiche du bien.',
			'Rattachez l\'écriture de nouveau après la clôture de 2026.',
			'Créez une fiche pour ce versement.',
			'la durée d\'amortissement qui reste au bien',
		];

		return array_combine($gestures, array_map(fn(string $gesture) => substr_count($html, $gesture), $gestures));

	}

	private function close(): \Throwable {

		\financialYear\FinancialYearLib::deleteCache($this->eStructure);

		return $this->replay('financialYear/index', 'doClose', 'POST', ['id' => $this->findFinancialYearByYear('2026')['id']], ['financialYear' => $this->findFinancialYearByYear('2026')['id']]);

	}

	private function readStatus(): string {
		return \financialYear\FinancialYear::model()->select('status')->whereStartDate('2026-01-01')->getValue('status');
	}

	private function readCheck(string $year = '2026'): ?array {

		$eFinancialYear = $this->findFinancialYearByYear($year);
		$checks = \financialYear\ClosingLib::getChecks($this->eStructure, $eFinancialYear, \financialYear\ClosingLib::getChecksData($this->eStructure, $eFinancialYear));

		return array_column($checks, NULL, 'key')['assetAddedLater'] ?? NULL;

	}

	private function getOperationIds(array $check): array {
		return $check['cOperationAssetLater']->getColumnCollection('operation')->getIds();
	}

	private function renderCheck(array $check): string {
		return new \ReflectionMethod(\financialYear\FinancialYearUi::class, 'closeCheckDetail')->invoke(new \financialYear\FinancialYearUi(), $this->eStructure, $this->findFinancialYearByYear('2026'), $check);
	}

	private function getAmortizations(Asset $eAsset, \financialYear\FinancialYear $eFinancialYear): array {
		return array_map(floatval(...), Amortization::model()->select('amount')->whereAsset($eAsset)->whereFinancialYear($eFinancialYear)->whereType(Amortization::ECONOMIC)->getColumn('amount'));
	}

}
?>
